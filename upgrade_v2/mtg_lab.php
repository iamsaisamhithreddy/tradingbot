<?php
// =============================================================================
// UPGRADE V2 — MTG1 LAB   (read-only: SELECT statements only)   ONE FILE, TWO VIEWS
//
//   upgrade_v2/mtg_lab.php                 candle & rule lab (default)
//   upgrade_v2/mtg_lab.php?view=explore    pattern explorer: news, sequence, candle patterns, look-alikes
//
// GOAL: fewer trades that need the 2nd attempt (MTG1) and more that win DIRECTLY on the first trade candle.
// Every trade is D = Direct win, M = needed MTG1, L = full loss, described by properties known at entry time.
//
// View "lab":     manual rule tester; ranking (z-scores); Direct vs MTG1 vs loss profile; learned skip rules
//                 (1 and 2 properties, tested on newer data); detail tables with train/test stability.
//                 Candle shape is measured relative to the trend: bN body, wtN trend-side wick, wcN counter-side wick
//                 (in average C1-C3 ranges); rN range; wtfN/wcfN/bfN relative to the candle's own range.
//                 &csv=1 downloads every trade with all properties.
// View "explore": news proximity (any / impact 3 / pair currencies), sequence (previous result, loss run, day so far,
//                 crowding), candle-pattern names re-checked old vs new, and a walk-forward look-alike (k-nearest) test.
//
// View "adv":     mtg_lab.php?view=adv&target=direct|win|second - RESEARCH-GRADE statistics: design effect and power, structural-break /
//                 runs / trend tests, Benjamini-Hochberg FDR over every bucket, walk-forward logistic regression and boosted stumps
//                 with out-of-sample AUC (permutation p), calibration and a day-clustered bootstrap trading simulation.
//
// View "scan":    mtg_lab.php?view=scan&budget=40  - ONE-OFF SCANNER (reads the DB, writes nothing to it). The database only keeps
//                 the 5 setup candles; this view re-reads the GitHub candle files ONLY for pair-days with a stored win/loss, replays the
//                 strategy and saves 28 numbers known on the close of the trigger candle to entry_context.csv: streak shape / fade,
//                 last-hour and 5-hour trend, position in the day range, and CONSOLIDATION before the setup (prior range width,
//                 efficiency ratio, chop, squeeze, breakout vs inside-range, moving-average distance/slope). The lab view picks the
//                 file up automatically. Keep the tab open (it continues by itself); reload the same URL to resume; &reset=1 restarts.
//                 (Volume is 0 in the files, so it is not used.)
// =============================================================================
ini_set('display_errors', 1);
error_reporting(E_ALL);
set_time_limit(240);
ini_set('memory_limit', '768M');

require dirname(__DIR__) . '/db.php';          // provides $conn
mysqli_report(MYSQLI_REPORT_OFF);

$view = $_GET['view'] ?? '';
$view = in_array($view, ['explore', 'scan', 'adv'], true) ? $view : 'lab';
$h   = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$pct = function ($v, $d = 1) { return $v === null ? '—' : number_format(100 * $v, $d) . '%'; };

function wilson(int $w, int $n, float $z = 1.96): array
{
    if ($n <= 0) return [0.0, 0.0];
    $p = $w / $n; $den = 1 + $z * $z / $n; $ctr = $p + $z * $z / (2 * $n);
    $mar = $z * sqrt(($p * (1 - $p) + $z * $z / (4 * $n)) / $n);
    return [max(0.0, ($ctr - $mar) / $den), min(1.0, ($ctr + $mar) / $den)];
}

if ($view === 'scan'):
set_time_limit(0);
$cfg = require __DIR__ . '/config.php';
require_once __DIR__ . '/source.php';
require_once __DIR__ . '/engine.php';

$isCli = php_sapi_name() === 'cli';
$args  = $isCli ? (function () { parse_str(implode('&', array_slice($GLOBALS['argv'], 1)), $a); return $a; })() : $_GET;
$budget = (int)($args['budget'] ?? $cfg['time_budget']);
$reset  = ($args['reset'] ?? '0') === '1';
$isDate = function ($v) { return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : ''; };
$from   = $isDate($args['from'] ?? '');            // optional test range, e.g. from=2016-01-01&to=2016-06-30
$to     = $isDate($args['to'] ?? '');
if (!$isCli) { ob_start(); header('Content-Type: text/plain; charset=utf-8'); }


$csvFile   = __DIR__ . '/entry_context.csv';
$stateFile = __DIR__ . '/entry_scan_state.json';
$cols = ['st_len', 'st_span', 'st_move', 'st_beyond', 'st_lastbody', 'st_bodyratio', 'st_meanbody', 'st_range_last',
         'st_cwick', 'st_rwick', 'st_closeloc', 'atr12', 'gap_t', 'ret1h', 'ret5h', 'day_pos', 'day_ext',
         // consolidation / market state BEFORE the setup (candles before C1, from the full day file)
         'pre_w12', 'pre_w24', 'pre_w48', 'pre_er24', 'pre_flips24', 'pre_comp', 'pre_brk3', 'pre_pos24', 'sd20', 'ma50_dist', 'ma20_slope',
         // classic indicators on the close of the trigger candle (bet direction: for an UP bet, low RSI/stoch/%B = oversold = streak exhausted)
         'rsi14', 'rsi7', 'stoch14', 'bb_pctb', 'bb_width', 'macd_h', 'macd_slope', 'adx14', 'di_diff', 'cci20', 'roc10', 'ema50_dist', 'ema100_dist', 'rsi14_c3',
         // market regime / range-bound measures before the setup (see entry_features)
         'er48', 'er96', 'chop14', 'vr4', 'vr8', 'atr_pct', 'rv_ratio', 'htf_dir3', 'day_mean_dist', 'donch_pos48', 'range_touch48',
         // OUTCOME ONLY (never used as filters): did candle 1..4 after the trigger close in the winning colour? 1 = yes, 0 = no, -1 = no data
         'nx1', 'nx2', 'nx3', 'nx4', 'nx5', 'nx6', 'nx7', 'nx8'];

// ---- list of pair-days that have at least one stored win/loss ----
$list = [];
$q = "SELECT p.pair_name AS pr, DATE(p.signal_generation_ist) AS d FROM prediction_trade_data p
      WHERE p.trade_result IN ('win','loss')"
   . ($from !== '' ? " AND p.signal_generation_ist >= '" . $conn->real_escape_string($from) . " 00:00:00'" : '')
   . ($to !== '' ? " AND p.signal_generation_ist <= '" . $conn->real_escape_string($to) . " 23:59:59'" : '')
   . " GROUP BY p.pair_name, DATE(p.signal_generation_ist) ORDER BY d, pr";
if ($res = $conn->query($q)) { while ($x = $res->fetch_row()) $list[] = [$x[0], $x[1]]; $res->free(); }
else { die("Cannot read prediction_trade_data: {$conn->error}\n"); }
$total = count($list);
if ($total === 0) die("No stored win/loss yet - run the backfill first.\n");
$key = md5($from . '|' . $to . '|' . implode(',', $cols) . '|' . $total . '|' . $list[0][1] . '|' . $list[$total - 1][1] . '|' . $list[(int)($total / 2)][0] . $list[(int)($total / 2)][1]);

$state = ['key' => $key, 'i' => 0, 'rows' => 0, 'files' => 0, 'missing' => 0, 'mismatch_class' => 0, 'no_idx' => 0];
if (!$reset && is_file($stateFile)) {
    $saved = json_decode(file_get_contents($stateFile), true);
    if (is_array($saved) && ($saved['key'] ?? '') === $key && is_file($csvFile)) $state = $saved;
}
if ($state['i'] === 0) {                           // fresh start: new CSV with header
    file_put_contents($csvFile, implode(',', array_merge(['pair', 'signal_ist', 'cls'], $cols)) . "\n");
    $state['rows'] = 0;
}

function load_news_for(mysqli $conn, string $date): array
{
    $ist = new DateTimeZone('Asia/Kolkata');
    $st  = $conn->prepare("SELECT impact, event_date, event_time FROM economic_events WHERE event_date = ?");
    if (!$st) return [];
    $st->bind_param('s', $date); $st->execute(); $st->bind_result($impact, $evDate, $evTime);
    $out = [];
    while ($st->fetch()) {
        $raw = trim((string)$evTime); $str = (strlen($raw) <= 8) ? $evDate . ' ' . $raw : $raw;
        try { $out[] = ['impact' => (int)$impact, 'time' => (new DateTime($str, $ist))->getTimestamp()]; } catch (Exception $e) {}
    }
    $st->close();
    return $out;
}

// ---- classic indicators (plain arrays of closes / highs / lows up to and including the last candle used) ----
function ind_rsi(array $c, int $n): float
{
    $cnt = count($c); if ($cnt <= $n) return 50.0;
    $g = 0.0; $l = 0.0;
    for ($i = 1; $i <= $n; $i++) { $d = $c[$i] - $c[$i - 1]; if ($d > 0) $g += $d; else $l -= $d; }
    $ag = $g / $n; $al = $l / $n;
    for ($i = $n + 1; $i < $cnt; $i++) { $d = $c[$i] - $c[$i - 1]; $ag = ($ag * ($n - 1) + max($d, 0)) / $n; $al = ($al * ($n - 1) + max(-$d, 0)) / $n; }
    return $al == 0 ? 100.0 : 100.0 - 100.0 / (1 + $ag / $al);
}
function ind_ema(array $a, int $n): array
{
    $k = 2.0 / ($n + 1); $out = []; $e = null;
    foreach ($a as $v) { $e = $e === null ? $v : $v * $k + $e * (1 - $k); $out[] = $e; }
    return $out;
}
function ind_adx(array $h, array $l, array $c, int $n): array      // [adx, +DI - -DI]
{
    $cnt = count($c); if ($cnt < 2 * $n + 2) return [20.0, 0.0];
    $tr = []; $pd = []; $md = [];
    for ($i = 1; $i < $cnt; $i++) {
        $up = $h[$i] - $h[$i - 1]; $dn = $l[$i - 1] - $l[$i];
        $tr[] = max($h[$i] - $l[$i], abs($h[$i] - $c[$i - 1]), abs($l[$i] - $c[$i - 1]));
        $pd[] = ($up > $dn && $up > 0) ? $up : 0.0; $md[] = ($dn > $up && $dn > 0) ? $dn : 0.0;
    }
    $str = array_sum(array_slice($tr, 0, $n)); $sp = array_sum(array_slice($pd, 0, $n)); $sm = array_sum(array_slice($md, 0, $n));
    $dx = []; $pdi = 0.0; $mdi = 0.0;
    for ($i = $n; $i <= count($tr); $i++) {
        if ($i > $n) { $str = $str - $str / $n + $tr[$i - 1]; $sp = $sp - $sp / $n + $pd[$i - 1]; $sm = $sm - $sm / $n + $md[$i - 1]; }
        $pdi = $str > 0 ? 100 * $sp / $str : 0.0; $mdi = $str > 0 ? 100 * $sm / $str : 0.0;
        $dx[] = ($pdi + $mdi) > 0 ? 100 * abs($pdi - $mdi) / ($pdi + $mdi) : 0.0;
    }
    if (count($dx) < $n) return [20.0, $pdi - $mdi];
    $adx = array_sum(array_slice($dx, 0, $n)) / $n;
    for ($i = $n; $i < count($dx); $i++) $adx = ($adx * ($n - 1) + $dx[$i]) / $n;
    return [$adx, $pdi - $mdi];
}

// numbers known on the close of the trigger candle; null when the file does not contain what is needed
function entry_features(array $candles, array $idxByTime, array $s): ?array
{
    $ev = $s['eval'];
    if (!isset($ev['time'], $idxByTime[$ev['time']], $idxByTime[$s['alert_time']])) return null;
    $evIdx = $idxByTime[$ev['time']]; $ai = $idxByTime[$s['alert_time']];
    $tradeIdx = ($ev['result'] === 'win' && $ev['reason'] === 'Direct Win') ? $evIdx : $evIdx - 1;
    $ti = $tradeIdx - 1;                                         // trigger candle = last streak candle, the one that completed the setup
    if ($ti < $ai || $tradeIdx >= count($candles)) return null;

    $o = $s['ohlc'];
    $avg = (($o[0]['H'] - $o[0]['L']) + ($o[1]['H'] - $o[1]['L']) + ($o[2]['H'] - $o[2]['L'])) / 3.0;
    if ($avg <= 0) return null;
    $bs = $s['direction'] === 'UP' ? 1 : -1;                     // bet direction
    $streakIsRed = $bs > 0;                                      // UP bet -> the streak candles are red
    $isStreak = fn(array $c) => $streakIsRed ? $c['close'] < $c['open'] : $c['close'] > $c['open'];

    $j = $ti; $len = 0;
    while ($j >= 0 && $isStreak($candles[$j])) { $len++; $j--; }
    if ($len < 1) return null;
    $first = $candles[$ti - $len + 1]; $lastC = $candles[$ti]; $tradeC = $candles[$tradeIdx];
    $bodies = []; for ($k = $ti - $len + 1; $k <= $ti; $k++) $bodies[] = abs($candles[$k]['close'] - $candles[$k]['open']);
    $R = $lastC['high'] - $lastC['low'];
    $contWick = $bs > 0 ? min($lastC['open'], $lastC['close']) - $lastC['low'] : $lastC['high'] - max($lastC['open'], $lastC['close']);
    $revWick  = $bs > 0 ? $lastC['high'] - max($lastC['open'], $lastC['close']) : min($lastC['open'], $lastC['close']) - $lastC['low'];

    $rs = 0.0; $n = 0; for ($k = max(0, $ti - 11); $k <= $ti; $k++) { $rs += $candles[$k]['high'] - $candles[$k]['low']; $n++; }
    $ret = function (int $back) use ($candles, $ti, $bs, $avg) {
        $b = max(0, $ti - $back); return ($candles[$ti]['close'] - $candles[$b]['close']) * $bs / $avg;
    };
    $hi = -INF; $lo = INF;
    for ($k = 0; $k <= $ti; $k++) { $hi = max($hi, $candles[$k]['high']); $lo = min($lo, $candles[$k]['low']); }
    $rng = $hi - $lo;
    $cl = $lastC['close'];

    // ---- consolidation / market state before the setup: candles before C1 (C1 = alert candle - 4) ----
    $p = $ai - 5;                                                 // last candle before the setup
    $win = function (int $L) use ($candles, $p, $o) {                  // [high, low] of the L candles ending at $p (as many as exist)
        $h = -INF; $l = INF; $a = max(0, $p - $L + 1);
        for ($k = $a; $k <= $p; $k++) { $h = max($h, $candles[$k]['high']); $l = min($l, $candles[$k]['low']); }
        return $p >= 0 ? [$h, $l] : [$o[0]['H'], $o[0]['L']];
    };
    [$h12, $l12] = $win(12); [$h24, $l24] = $win(24); [$h48, $l48] = $win(48);
    $pre = ['w12' => ($h12 - $l12) / $avg, 'w24' => ($h24 - $l24) / $avg, 'w48' => ($h48 - $l48) / $avg];
    $a24 = max(0, $p - 23); $path = 0.0; $flips = 0; $nn = 0;
    for ($k = $a24 + 1; $k <= $p; $k++) {
        $path += abs($candles[$k]['close'] - $candles[$k - 1]['close']);
        if (($candles[$k]['close'] >= $candles[$k]['open']) !== ($candles[$k - 1]['close'] >= $candles[$k - 1]['open'])) $flips++;
        $nn++;
    }
    $er = ($p > $a24 && $path > 0) ? abs($candles[$p]['close'] - $candles[$a24]['close']) / $path : 0.0;       // 1 = straight line, 0 = pure chop
    $rangeMean = function (int $from, int $to) use ($candles) {
        $from = max(0, $from); if ($to < $from) return null; $sum = 0.0; for ($k = $from; $k <= $to; $k++) $sum += $candles[$k]['high'] - $candles[$k]['low'];
        return $sum / ($to - $from + 1);
    };
    $rNear = $rangeMean($p - 23, $p); $rFar = $rangeMean($p - 71, $p - 24);
    $comp = ($rNear !== null && $rFar !== null && $rFar > 0) ? $rNear / $rFar : 1.0;                             // < 1 = squeezing
    $c3c = $o[2]['C'];
    $brk = $bs > 0 ? ($c3c - $h24) / $avg : ($l24 - $c3c) / $avg;                                                  // > 0: C3 closed beyond the prior 24-candle range (breakout); < 0: still inside it
    $pos = ($h24 - $l24) > 0 ? ($bs > 0 ? ($c3c - $l24) / ($h24 - $l24) : ($h24 - $c3c) / ($h24 - $l24)) : 0.5;
    $a20 = max(0, $p - 19); $m = 0.0; $cn = 0; for ($k = $a20; $k <= $p; $k++) { $m += $candles[$k]['close']; $cn++; }
    $m = $cn ? $m / $cn : 0.0; $v = 0.0; for ($k = $a20; $k <= $p; $k++) $v += pow($candles[$k]['close'] - $m, 2);
    $sd20 = $cn > 1 ? sqrt($v / $cn) / $avg : 0.0;
    $sma = function (int $end, int $len) use ($candles) {
        $a = max(0, $end - $len + 1); $sum = 0.0; $c = 0; for ($k = $a; $k <= $end; $k++) { $sum += $candles[$k]['close']; $c++; } return $c ? $sum / $c : 0.0;
    };

    // ---- indicators at the trigger candle ($ti) and, for rsi14_c3, at C3 ----
    $iC = []; $iH = []; $iL = [];
    for ($k = 0; $k <= $ti; $k++) { $iC[] = $candles[$k]['close']; $iH[] = $candles[$k]['high']; $iL[] = $candles[$k]['low']; }
    $nI = count($iC);
    $rsi14 = ind_rsi($iC, 14); $rsi7 = ind_rsi($iC, 7);
    $rsiC3 = ind_rsi(array_slice($iC, 0, max(2, $ai - 1)), 14);                // up to and including C3 (alert candle - 2)
    $hh = max(array_slice($iH, -14)); $ll = min(array_slice($iL, -14));
    $stoch = ($hh - $ll) > 0 ? 100 * ($cl - $ll) / ($hh - $ll) : 50.0;
    $w20 = array_slice($iC, -20); $bm = array_sum($w20) / count($w20); $bv = 0.0; foreach ($w20 as $y) $bv += ($y - $bm) * ($y - $bm);
    $bsd = sqrt($bv / count($w20)); $bbU = $bm + 2 * $bsd; $bbL = $bm - 2 * $bsd;
    $pctb = ($bbU - $bbL) > 0 ? ($cl - $bbL) / ($bbU - $bbL) : 0.5;
    $e12 = ind_ema($iC, 12); $e26 = ind_ema($iC, 26); $macd = [];
    for ($k = 0; $k < $nI; $k++) $macd[] = $e12[$k] - $e26[$k];
    $sig9 = ind_ema($macd, 9); $hist = $macd[$nI - 1] - $sig9[$nI - 1]; $hist3 = $nI > 4 ? $macd[$nI - 4] - $sig9[$nI - 4] : $hist;
    [$adx, $diDiff] = ind_adx($iH, $iL, $iC, 14);
    $tpS = []; for ($k = max(0, $nI - 20); $k < $nI; $k++) $tpS[] = ($iH[$k] + $iL[$k] + $iC[$k]) / 3;
    $tpm = array_sum($tpS) / count($tpS); $md = 0.0; foreach ($tpS as $y) $md += abs($y - $tpm); $md /= count($tpS);
    $cci = $md > 0 ? (end($tpS) - $tpm) / (0.015 * $md) : 0.0;
    $roc = $nI > 10 ? ($cl - $iC[$nI - 11]) * $bs / $avg : 0.0;
    $e50 = ind_ema($iC, 50); $e100 = ind_ema($iC, 100);
    $flip = fn(float $v) => $bs > 0 ? $v : 100.0 - $v;                         // 0 = most exhausted in the streak direction

    // ---- market regime / range-bound measures (all from candles before the setup unless stated) ----
    $pe = max(1, min($p, $nI - 1));
    $cP = array_slice($iC, 0, $pe + 1);
    $erf = function (array $c, int $n) {                                       // efficiency ratio: 1 = straight line, 0 = pure chop
        $m = count($c); $n = min($n, $m - 1); if ($n < 2) return 0.5;
        $path = 0.0; for ($i = $m - $n; $i < $m; $i++) $path += abs($c[$i] - $c[$i - 1]);
        return $path > 0 ? abs($c[$m - 1] - $c[$m - 1 - $n]) / $path : 0.0;
    };
    $er48 = $erf($cP, 48); $er96 = $erf($cP, 96);
    $a14 = max(1, $pe - 13); $sumTr = 0.0; $hh14 = -INF; $ll14 = INF;          // choppiness index: 100 = range-bound, 0 = trending
    for ($k = $a14; $k <= $pe; $k++) { $sumTr += max($iH[$k] - $iL[$k], abs($iH[$k] - $iC[$k - 1]), abs($iL[$k] - $iC[$k - 1])); $hh14 = max($hh14, $iH[$k]); $ll14 = min($ll14, $iL[$k]); }
    $chop = ($hh14 - $ll14) > 0 && $sumTr > 0 ? 100 * log10($sumTr / ($hh14 - $ll14)) / log10(max(2, $pe - $a14 + 1)) : 50.0;
    $vrf = function (array $c, int $q) {                                       // Lo-MacKinlay variance ratio: <1 mean-reverting, >1 trending
        if (count($c) < 40) return 1.0; $c = array_slice($c, -97); $m = count($c);
        $r1 = []; for ($i = 1; $i < $m; $i++) $r1[] = log($c[$i] / $c[$i - 1]);
        $mu = array_sum($r1) / count($r1); $v1 = 0.0; foreach ($r1 as $x) $v1 += ($x - $mu) * ($x - $mu); $v1 /= max(1, count($r1) - 1);
        $rq = []; for ($i = $q; $i < $m; $i++) $rq[] = log($c[$i] / $c[$i - $q]);
        if (count($rq) < 10 || $v1 <= 0) return 1.0;
        $mq = array_sum($rq) / count($rq); $vq = 0.0; foreach ($rq as $x) $vq += ($x - $mq) * ($x - $mq); $vq /= max(1, count($rq) - 1);
        return $vq / ($q * $v1);
    };
    $vr4 = $vrf($cP, 4); $vr8 = $vrf($cP, 8);
    $trs = [0.0]; for ($k = 1; $k < $nI; $k++) $trs[$k] = max($iH[$k] - $iL[$k], abs($iH[$k] - $iC[$k - 1]), abs($iL[$k] - $iC[$k - 1]));
    $atrS = []; $runTr = 0.0;                                                  // ATR(14) series -> percentile of the latest value in the last 100
    for ($k = 1; $k < $nI; $k++) { $runTr += $trs[$k]; if ($k > 14) $runTr -= $trs[$k - 14]; if ($k >= 14) $atrS[] = $runTr / 14; }
    $lastA = $atrS ? end($atrS) : 0.0; $winA = array_slice($atrS, -101, 100); $below = 0; foreach ($winA as $y) if ($y <= $lastA) $below++;
    $atrPct = $winA ? $below / count($winA) : 0.5;
    $retS = function (int $n) use ($iC, $nI) {
        $r = []; for ($k = max(1, $nI - $n); $k < $nI; $k++) $r[] = log($iC[$k] / $iC[$k - 1]);
        if (count($r) < 2) return 0.0; $mu = array_sum($r) / count($r); $v = 0.0; foreach ($r as $x) $v += ($x - $mu) * ($x - $mu);
        return sqrt($v / (count($r) - 1));
    };
    $s96 = $retS(96); $rvRatio = $s96 > 0 ? $retS(12) / $s96 : 1.0;           // <1 market calming down, >1 heating up
    $hd = function (int $a, int $b) use ($iC) { return ($a < 0 || $b < 0) ? 0.0 : $iC[$a] - $iC[$b]; };
    $sg3 = function (float $v) { return $v > 0 ? 1 : ($v < 0 ? -1 : 0); };
    $htf = ($sg3($hd($nI - 1, $nI - 13)) + $sg3($hd($nI - 13, $nI - 25)) + $sg3($hd($nI - 25, $nI - 37))) * $bs;    // last 3 hours: +3 = all with your bet
    $dayMean = array_sum($iC) / $nI;
    $hh48 = max(array_slice($iH, -48)); $ll48 = min(array_slice($iL, -48));
    $don = ($hh48 - $ll48) > 0 ? ($bs > 0 ? ($cl - $ll48) / ($hh48 - $ll48) : ($hh48 - $cl) / ($hh48 - $ll48)) : 0.5;
    $R48 = $h48 - $l48; $touch = 0; $cnt48 = 0;                                // how often the prior 48-candle range edges were tested
    for ($k = max(0, $p - 47); $k <= $p && $k < $nI; $k++) { $cnt48++; if ($iH[$k] >= $h48 - 0.1 * $R48) $touch++; if ($iL[$k] <= $l48 + 0.1 * $R48) $touch++; }
    $touchN = $cnt48 ? $touch / $cnt48 : 0.0;

    $nxf = [];
    for ($k = 1; $k <= 8; $k++) {
        $ix = $tradeIdx + $k - 1;
        if ($ix >= count($candles)) { $nxf[$k] = -1; continue; }
        $cc = $candles[$ix];
        $nxf[$k] = ($bs > 0 ? $cc['close'] > $cc['open'] : $cc['close'] < $cc['open']) ? 1 : 0;
    }

    return [
        'nx1' => $nxf[1], 'nx2' => $nxf[2], 'nx3' => $nxf[3], 'nx4' => $nxf[4], 'nx5' => $nxf[5], 'nx6' => $nxf[6], 'nx7' => $nxf[7], 'nx8' => $nxf[8],
        'rsi14' => $flip($rsi14), 'rsi7' => $flip($rsi7), 'stoch14' => $flip($stoch), 'bb_pctb' => $bs > 0 ? $pctb : 1 - $pctb,
        'bb_width' => ($bbU - $bbL) / $avg, 'macd_h' => $hist * $bs / $avg, 'macd_slope' => ($hist - $hist3) * $bs / $avg,
        'adx14' => $adx, 'di_diff' => $diDiff * $bs, 'cci20' => $cci * $bs / 100.0, 'roc10' => $roc,
        'ema50_dist' => ($cl - $e50[$nI - 1]) * $bs / $avg, 'ema100_dist' => ($cl - $e100[$nI - 1]) * $bs / $avg, 'rsi14_c3' => $flip($rsiC3),
        'er48' => $er48, 'er96' => $er96, 'chop14' => $chop, 'vr4' => $vr4, 'vr8' => $vr8, 'atr_pct' => $atrPct, 'rv_ratio' => $rvRatio, 'htf_dir3' => (float)$htf,
        'day_mean_dist' => ($cl - $dayMean) * $bs / $avg, 'donch_pos48' => $don, 'range_touch48' => $touchN,
        'pre_w12' => $pre['w12'], 'pre_w24' => $pre['w24'], 'pre_w48' => $pre['w48'], 'pre_er24' => $er,
        'pre_flips24' => $nn > 0 ? $flips / $nn : 0.0, 'pre_comp' => $comp, 'pre_brk3' => $brk, 'pre_pos24' => $pos, 'sd20' => $sd20,
        'ma50_dist' => ($cl - $sma($ti, 50)) * $bs / $avg, 'ma20_slope' => ($sma($ti, 20) - $sma(max(0, $ti - 12), 20)) * $bs / $avg,
        'st_len' => $len, 'st_span' => $ti - $ai + 1,
        'st_move' => ($first['open'] - $cl) * $bs / $avg,
        'st_beyond' => ($s['target'] - $cl) * $bs / $avg,
        'st_lastbody' => abs($lastC['close'] - $lastC['open']) / $avg,
        'st_bodyratio' => $bodies[0] > 0 ? min(5.0, end($bodies) / $bodies[0]) : 5.0,
        'st_meanbody' => (array_sum($bodies) / count($bodies)) / $avg,
        'st_range_last' => $R / $avg,
        'st_cwick' => $contWick / $avg, 'st_rwick' => $revWick / $avg,
        'st_closeloc' => $R > 0 ? ($bs > 0 ? ($cl - $lastC['low']) / $R : ($lastC['high'] - $cl) / $R) : 0.5,
        'atr12' => ($rs / max(1, $n)) / $avg,
        'gap_t' => ($tradeC['open'] - $cl) * $bs / $avg,
        'ret1h' => $ret(12), 'ret5h' => $ret(60),
        'day_pos' => $rng > 0 ? ($bs > 0 ? ($cl - $lo) / $rng : ($hi - $cl) / $rng) : 0.5,
        'day_ext' => ($bs > 0 ? $cl - $lo : $hi - $cl) / $avg,
    ];
}

// download many day files at once (curl_multi); failures fall back to the normal retrying download
function scan_fetch_many(array $cfg, array $batch): array
{
    $out = array_fill(0, count($batch), false);
    if (!is_dir($cfg['temp_dir'])) @mkdir($cfg['temp_dir'], 0755, true);
    $mh = curl_multi_init(); $hs = [];
    foreach ($batch as $k => [$pair, $date]) {
        if (is_local_day($date)) { $out[$k] = acquire_day_file($cfg, $pair, $date); continue; }      // current week = hosting file
        $name = "FX_{$pair}-{$date}.csv"; $year = substr($date, 0, 4);
        $url = "https://raw.githubusercontent.com/{$cfg['github_owner']}/{$cfg['repo_prefix']}{$year}/{$cfg['branch']}/{$pair}/{$name}";
        $tmp = $cfg['temp_dir'] . '/' . $name . '.' . getmypid() . '.' . $k; $fh = fopen($tmp, 'wb'); if (!$fh) continue;
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40]);
        curl_multi_add_handle($mh, $ch); $hs[$k] = [$ch, $fh, $tmp];
    }
    $running = 0;
    do { curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1.0); } while ($running > 0);
    foreach ($hs as $k => [$ch, $fh, $tmp]) {
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($mh, $ch); curl_close($ch); fclose($fh);
        if ($code === 200) $out[$k] = ['path' => $tmp, 'temp' => true];
        elseif ($code === 404) { @unlink($tmp); }       // stays false -> acquire_day_file tries the tradingbot repo too
        else @unlink($tmp);                                                 // stays false -> retried one by one with back-off
    }
    curl_multi_close($mh);
    return $out;
}

// ---- main loop ----
$t0 = time(); $ist = new DateTimeZone('Asia/Kolkata');
$out = fopen($csvFile, 'a');
$stopErr = false; $done = false;
$news = null; $newsDate = null;
echo "ENTRY SCAN" . ($from . $to !== '' ? " [test range {$from} .. {$to}]" : '') . ": {$total} pair-days with stored trades; csv = " . basename($csvFile) . "\n";

$par = max(1, min(24, (int)($args['par'] ?? 10)));                // files downloaded at the same time
for ($i = $state['i']; $i < $total; ) {
    if (time() - $t0 >= $budget) break;
    $batch = array_slice($list, $i, $par); $bn = count($batch);
    $files = scan_fetch_many($cfg, $batch);
    for ($bi = 0; $bi < $bn; $bi++, $i++) {
        [$pair, $date] = $batch[$bi]; $f = $files[$bi];
        if ($f === false) {
            try { $f = acquire_day_file($cfg, $pair, $date); }
            catch (RuntimeException $e) {
                echo "  ERROR {$pair} {$date}: " . $e->getMessage() . "\n"; $stopErr = true;
                for ($k = $bi + 1; $k < $bn; $k++) release_day_file($files[$k] ?: null);
                break 2;
            }
        }
        if ($f === null) { $state['missing']++; $state['i'] = $i + 1; continue; }
        $state['files']++;
        $candles = read_day_candles($f['path'], $date);
        release_day_file($f);
        if (count($candles) >= 5) {
            if ($newsDate !== $date) { $news = load_news_for($conn, $date); $newsDate = $date; }
            $idx = []; foreach ($candles as $k => $c) $idx[$c['time']] = $k;
            $r = scan_day($cfg, $pair, $date, $candles, $news, true);
            foreach ($r['signals'] as $sg) {
                $rs = $sg['eval']['result'];
                if ($rs !== 'win' && $rs !== 'loss') continue;
                $cls = $rs === 'loss' ? 'L' : ($sg['eval']['reason'] === 'Direct Win' ? 'D' : 'M');
                $feat = entry_features($candles, $idx, $sg);
                if ($feat === null) { $state['no_idx']++; continue; }
                $sigT = (new DateTime('@' . $sg['alert_time']))->setTimezone($ist)->format('Y-m-d H:i:s');
                $row = [$pair, $sigT, $cls]; foreach ($cols as $cc) $row[] = round($feat[$cc], 5);
                fputcsv($out, $row); $state['rows']++;
            }
        }
        unset($candles);
        $state['i'] = $i + 1;
    }
    file_put_contents($stateFile, json_encode($state));
}
fclose($out);
if ($state['i'] >= $total) $done = true;
file_put_contents($stateFile, json_encode($state));

$runSecs = max(1, time() - $t0);
echo sprintf("PROGRESS %.1f%%  (%d of %d pair-days) | rows written so far: %d | files %d, missing %d, unreadable %d | %d parallel downloads\n",
    100 * $state['i'] / $total, $state['i'], $total, $state['rows'], $state['files'], $state['missing'], $state['no_idx'], $par);
echo "\n" . ($done ? "DONE - open mtg_lab.php: the new entry-path properties are now in the analysis."
                    : ($stopErr ? "STOPPED on an error at pair-day {$state['i']} (reload to retry - it resumes here)" : "PAUSED (reload to continue)")) . "\n";
if (!$isCli && !$done && !$stopErr) {
    $q2 = $_GET; unset($q2['reset']);
    header('Refresh: 2; url=' . strtok($_SERVER['REQUEST_URI'], '?') . '?' . http_build_query($q2));
}
exit;
endif;

if ($view === 'explore'):
$payout = max(0.1, min(2.0, (float)($_GET['payout'] ?? 0.85)));
$minN   = max(10, min(2000, (int)($_GET['min_n'] ?? 40)));
$K      = max(5, min(300, (int)($_GET['k'] ?? 40)));
$step   = max(1, min(10, (int)($_GET['step'] ?? 2)));        // evaluate every n-th trade in the similarity test (speed)
$showTop = max(1, min(40, (int)($_GET['show'] ?? 12)));
$be     = 1 / (1 + $payout);

$evDirect = function (int $d, int $m, int $l) use ($payout) { $n = $d + $m + $l; return $n ? ($d * $payout - ($m + $l)) / $n : 0.0; };

// ---------------------------------------------------------------- load trades
$sql = "SELECT p.pair_name AS pr, p.signal_generation_ist AS t, p.signal_evaluation AS e, p.trade_direction AS dir,
               p.price_target AS tg, p.trade_result AS res, p.reason AS why,
               r.O1,r.H1,r.L1,r.C1, r.O2,r.H2,r.L2,r.C2, r.O3,r.H3,r.L3,r.C3, r.O4,r.H4,r.L4,r.C4, r.O5,r.H5,r.L5,r.C5
        FROM prediction_trade_data p JOIN raw_trade_data r ON r.id = p.raw_trade_id
        WHERE p.trade_result IN ('win','loss')
        ORDER BY p.signal_generation_ist, p.raw_trade_id";
$raw = []; $err = null;
if ($res = $conn->query($sql)) { while ($x = $res->fetch_assoc()) $raw[] = $x; $res->free(); } else { $err = $conn->error; }

// ---------------------------------------------------------------- news tables
$evT = []; $evI = []; $evN = []; $dayNews = []; $newsOk = true;
if ($res = $conn->query("SELECT event_name, impact, event_time FROM economic_events WHERE impact >= 2 AND TIME(event_time) <> '00:00:00' ORDER BY event_time")) {
    while ($x = $res->fetch_assoc()) { $evT[] = strtotime($x['event_time']); $evI[] = (int)$x['impact']; $evN[] = (string)$x['event_name']; }
    $res->free();
} else { $newsOk = false; }
if ($res = $conn->query("SELECT DATE(event_time) AS d, MAX(impact) AS m, SUM(impact = 3) AS c3 FROM economic_events GROUP BY DATE(event_time)")) {
    while ($x = $res->fetch_assoc()) $dayNews[$x['d']] = [(int)$x['m'], (int)$x['c3']];
    $res->free();
}
$nEv = count($evT);
$kw = [
    'AUD' => ['AUD', 'RBA', 'Australia', 'Cash Rate'], 'USD' => ['USD', 'Fed ', 'FOMC', 'Federal', 'Nonfarm', 'NFP', 'Unemployment Claims', 'ISM', 'Retail Sales'],
    'GBP' => ['GBP', 'BOE', 'BoE', 'UK ', 'British', 'Official Bank Rate'], 'EUR' => ['EUR', 'ECB', 'German', 'Euro', 'ZEW', 'Refinancing'],
    'JPY' => ['JPY', 'BOJ', 'BoJ', 'Japan'], 'CAD' => ['CAD', 'BOC', 'BoC', 'Canad', 'Overnight Rate'],
    'CHF' => ['CHF', 'SNB', 'Swiss'], 'NZD' => ['NZD', 'RBNZ', 'New Zealand'],
];
$evMatch = function (int $ei, string $cur) use ($evN, $kw) {
    foreach ($kw[$cur] ?? [$cur] as $w) if (stripos($evN[$ei], $w) !== false) return true;
    return false;
};
$lowerBound = function (int $ts) use ($evT, $nEv) {           // first index with time > ts
    $lo = 0; $hi = $nEv;
    while ($lo < $hi) { $m = ($lo + $hi) >> 1; if ($evT[$m] <= $ts) $lo = $m + 1; else $hi = $m; }
    return $lo;
};
$minBucket = function (?float $m, array $cuts, string $none) {
    if ($m === null) return $none;
    $prev = 0;
    foreach ($cuts as $c) { if ($m < $c) return ($prev === 0 ? '<' . $c : $prev . '-' . $c) . ' min'; $prev = $c; }
    return $prev . '+ min';
};

// ---------------------------------------------------------------- features per trade
$sgn = function ($v) { return $v > 0 ? '+' : '-'; };
$trades = []; $seen = []; $dupSkipped = 0; $pairAvg = [];
foreach ($raw as $x) {
    $dk = $x['pr'] . '|' . $x['t'];
    if (isset($seen[$dk])) { $dupSkipped++; continue; }
    $seen[$dk] = true;
    $c = [];
    for ($i = 1; $i <= 5; $i++) $c[$i] = ['O' => (float)$x["O$i"], 'H' => (float)$x["H$i"], 'L' => (float)$x["L$i"], 'C' => (float)$x["C$i"]];
    $avg = (($c[1]['H'] - $c[1]['L']) + ($c[2]['H'] - $c[2]['L']) + ($c[3]['H'] - $c[3]['L'])) / 3.0;
    $r3 = $c[3]['H'] - $c[3]['L']; $b3 = abs($c[3]['C'] - $c[3]['O']);
    if ($avg <= 0 || $r3 <= 0 || $b3 <= 0) continue;
    $up = $x['dir'] === 'UP'; $sg = $up ? 1 : -1;
    $twoPull = ($up && $c[5]['C'] < $c[5]['O']) || (!$up && $c[5]['C'] > $c[5]['O']);
    $last = $twoPull ? 5 : 4;
    $bd = $wt = $wc = $rg = [];
    for ($i = 1; $i <= 5; $i++) {
        $rg[$i] = $c[$i]['H'] - $c[$i]['L']; $bd[$i] = abs($c[$i]['C'] - $c[$i]['O']);
        $top = max($c[$i]['O'], $c[$i]['C']); $bot = min($c[$i]['O'], $c[$i]['C']);
        $wt[$i] = $up ? $c[$i]['H'] - $top : $bot - $c[$i]['L'];
        $wc[$i] = $up ? $bot - $c[$i]['L'] : $c[$i]['H'] - $top;
    }
    $tgt = (float)$x['tg'];
    $dist = ($up ? $c[5]['C'] - $tgt : $tgt - $c[5]['C']) / $avg;
    $ext = $up ? ($twoPull ? min($c[4]['L'], $c[5]['L']) : $c[4]['L']) : ($twoPull ? max($c[4]['H'], $c[5]['H']) : $c[4]['H']);
    $depth = $up ? ($c[3]['C'] - $ext) / $r3 : ($ext - $c[3]['C']) / $r3;

    // candle "name": direction in trend sense, body size class, long wick flags
    $sig = function (int $i) use ($c, $bd, $wt, $wc, $avg, $sg, $sgn) {
        $b = $bd[$i] / $avg;
        return $sgn(($c[$i]['C'] - $c[$i]['O']) * $sg) . ($b < 0.25 ? 's' : ($b < 0.6 ? 'm' : 'L')) . ($wt[$i] / $avg > 0.3 ? 'T' : '') . ($wc[$i] / $avg > 0.3 ? 'C' : '');
    };

    $cls = $x['res'] === 'loss' ? 'L' : (stripos((string)$x['why'], 'MTG1') !== false ? 'M' : 'D');
    $ts = strtotime($x['t']); $te = strtotime($x['e']) ?: $ts;

    // ---- news
    $f = [];
    if ($newsOk) {
        $ix = $lowerBound($ts);                                  // events before: < ix ; after: >= ix
        $pa = $ix > 0 ? ($ts - $evT[$ix - 1]) / 60 : null; if ($pa !== null && $pa > 720) $pa = null;
        $na = $ix < $nEv ? ($evT[$ix] - $ts) / 60 : null; if ($na !== null && $na > 720) $na = null;
        $p3 = null; for ($j = $ix - 1; $j >= 0 && $ts - $evT[$j] <= 43200; $j--) if ($evI[$j] == 3) { $p3 = ($ts - $evT[$j]) / 60; break; }
        $n3 = null; for ($j = $ix; $j < $nEv && $evT[$j] - $ts <= 43200; $j++) if ($evI[$j] == 3) { $n3 = ($evT[$j] - $ts) / 60; break; }
        $b = substr($x['pr'], 0, 3); $q = substr($x['pr'], 3, 3);
        $pp = null; for ($j = $ix - 1; $j >= 0 && $ts - $evT[$j] <= 43200; $j--) if ($evMatch($j, $b) || $evMatch($j, $q)) { $pp = ($ts - $evT[$j]) / 60; break; }
        $pn = null; for ($j = $ix; $j < $nEv && $evT[$j] - $ts <= 43200; $j++) if ($evMatch($j, $b) || $evMatch($j, $q)) { $pn = ($evT[$j] - $ts) / 60; break; }
        $cutsP = [30, 60, 120, 240]; $cutsN = [15, 30, 60, 120, 240];
        $f['news_prev_any']  = $minBucket($pa, $cutsP, 'none in 12h');
        $f['news_next_any']  = $minBucket($na, $cutsN, 'none in 12h');
        $f['news_prev_imp3'] = $minBucket($p3, $cutsP, 'none in 12h');
        $f['news_next_imp3'] = $minBucket($n3, $cutsN, 'none in 12h');
        $f['news_prev_pair'] = $minBucket($pp, $cutsP, 'none in 12h');
        $f['news_next_pair'] = $minBucket($pn, $cutsN, 'none in 12h');
        $dn = $dayNews[substr($x['t'], 0, 10)] ?? [0, 0];
        $f['news_day'] = 'highest impact ' . $dn[0] . ', impact-3 events: ' . min(2, $dn[1]) . ($dn[1] > 1 ? '+' : '');
    }
    // ---- calendar / currency
    $f['base_ccy'] = substr($x['pr'], 0, 3); $f['quote_ccy'] = substr($x['pr'], 3, 3);
    $f['month'] = date('m', $ts) . ' ' . date('M', $ts);
    // ---- candle patterns
    $f['pat_c123'] = $sig(1) . ' ' . $sig(2) . ' ' . $sig(3);
    $f['pat_c45']  = $sig(4) . ' ' . $sig(5);
    $f['pat_c345'] = $sig(3) . ' | ' . $sig(4) . ' ' . $sig(5);
    $f['pat_dir_target'] = (trim((string)(explode(' ', (string)$x['why'])[1] ?? '')) ?: 'unknown') . ' / C5 ' . $sig(5);

    $trades[] = [
        'ts' => $ts, 'te' => $te, 'date' => substr($x['t'], 0, 10), 'pair' => $x['pr'], 'cls' => $cls, 'ci' => ['D' => 0, 'M' => 1, 'L' => 2][$cls], 'f' => $f,
        'v' => [$dist, $avg, abs($c[3]['C'] - $c[1]['O']) / $avg, $b3 / $r3, $up ? ($c[3]['C'] - $c[3]['L']) / $r3 : ($c[3]['H'] - $c[3]['C']) / $r3,
                $wt[3] / $r3, $wc[3] / $r3, $depth, $bd[4] / $b3, $rg[4] > 0 ? $bd[4] / $rg[4] : 0.0, $rg[4] > 0 ? $wt[4] / $rg[4] : 0.0,
                $rg[4] > 0 ? $wc[4] / $rg[4] : 0.0, $rg[5] / $avg, ($c[5]['C'] - $c[5]['O']) * $sg / $avg],
    ];
    $pairAvg[$x['pr']][] = $avg;
}
unset($raw);
$N = count($trades);
$pairMed = [];
foreach ($pairAvg as $p => $a) { sort($a); $pairMed[$p] = $a[(int)(count($a) / 2)]; }
foreach ($trades as &$t) { $t['v'][1] = $pairMed[$t['pair']] > 0 ? $t['v'][1] / $pairMed[$t['pair']] : 1.0; }
unset($t);

// ---- sequence features (only information available when the signal is generated: earlier trades that already finished)
$byPair = []; $byDay = []; $sameTs = [];
foreach ($trades as $t) { $sameTs[$t['ts']] = ($sameTs[$t['ts']] ?? 0) + 1; }
$prevName = ['D' => 'Direct win', 'M' => 'MTG1 win', 'L' => 'loss'];
foreach ($trades as $i => &$t) {
    $p = $t['pair'];
    $list = $byPair[$p] ?? [];
    $pr = null;
    for ($j = count($list) - 1; $j >= 0; $j--) if ($list[$j][1] <= $t['ts']) { $pr = $list[$j]; break; }
    $t['f']['prev_result_pair'] = $pr ? 'after ' . $prevName[$pr[2]] : 'first trade of the pair';
    $lossRun = 0;
    for ($j = count($list) - 1; $j >= 0; $j--) { if ($list[$j][1] > $t['ts']) continue; if ($list[$j][2] === 'L') $lossRun++; else break; }
    $t['f']['loss_run_pair'] = $lossRun >= 3 ? '3+ losses in a row' : ($lossRun . ' loss' . ($lossRun === 1 ? '' : 'es') . ' in a row');
    $gap = $list ? ($t['ts'] - end($list)[0]) / 60 : null;
    $t['f']['gap_prev_pair'] = $gap === null ? 'first ever' : ($gap < 30 ? '< 30 min' : ($gap < 120 ? '30-120 min' : ($gap < 1440 ? '2 h - 1 day' : '> 1 day')));
    $today = 0; foreach ($list as $e) if (substr(date('Y-m-d', $e[0]), 0, 10) === $t['date']) $today++;
    $t['f']['signal_no_today_pair'] = $today === 0 ? '1st of the day' : ($today === 1 ? '2nd of the day' : '3rd or later');
    $t['f']['pairs_same_candle'] = $sameTs[$t['ts']] >= 3 ? '3+ pairs' : ($sameTs[$t['ts']] . ' pair' . ($sameTs[$t['ts']] > 1 ? 's' : ''));
    $net = 0; $cntDay = 0;
    foreach ($byDay[$t['date']] ?? [] as $e) if ($e[1] <= $t['ts']) { $cntDay++; $net += $e[2] === 'L' ? -1 : 1; }
    $t['f']['day_so_far'] = $cntDay === 0 ? 'no finished trade yet' : ($net <= -3 ? 'bad day (net <= -3)' : ($net < 0 ? 'slightly negative' : ($net == 0 ? 'even' : ($net < 3 ? 'slightly positive' : 'good day (net >= 3)'))));
    $byPair[$p][] = [$t['ts'], $t['te'], $t['cls']];
    $byDay[$t['date']][] = [$t['ts'], $t['te'], $t['cls']];
}
unset($t);

// ---------------------------------------------------------------- split & baselines
$split = (isset($_GET['split']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['split'])) ? $_GET['split'] : '';
if ($split === '' && $N) { $split = date('Y-m-d', $trades[(int)floor(0.65 * ($N - 1))]['ts']); }
$splitTs = strtotime($split . ' 00:00:00');
$base = [0, 0, 0]; $pb = [[0, 0, 0], [0, 0, 0]];
foreach ($trades as $t) { $base[$t['ci']]++; $pb[$t['ts'] < $splitTs ? 0 : 1][$t['ci']]++; }
$baseD = $N ? $base[0] / $N : 0;
$bP = [array_sum($pb[0]) ? $pb[0][0] / array_sum($pb[0]) : 0, array_sum($pb[1]) ? $pb[1][0] / array_sum($pb[1]) : 0];

$featList = [];
if ($N) foreach (array_keys($trades[0]['f']) as $k) $featList[] = $k;
$titles = [
    'news_prev_any' => 'NEWS: minutes since last impact 2-3 event (any)', 'news_next_any' => 'NEWS: minutes until next impact 2-3 event (any)',
    'news_prev_imp3' => 'NEWS: minutes since last impact-3 event', 'news_next_imp3' => 'NEWS: minutes until next impact-3 event',
    'news_prev_pair' => 'NEWS: minutes since last event naming the pair\'s currencies', 'news_next_pair' => 'NEWS: minutes until next event naming the pair\'s currencies',
    'news_day' => 'NEWS: size of the news day', 'base_ccy' => 'Base currency', 'quote_ccy' => 'Quote currency', 'month' => 'Month of year',
    'prev_result_pair' => 'SEQUENCE: previous finished trade on this pair', 'loss_run_pair' => 'SEQUENCE: losses in a row on this pair',
    'gap_prev_pair' => 'SEQUENCE: time since previous signal on this pair', 'signal_no_today_pair' => 'SEQUENCE: signal number today on this pair',
    'pairs_same_candle' => 'SEQUENCE: pairs signalling in the same candle', 'day_so_far' => 'SEQUENCE: how the day has gone so far (all pairs)',
    'pat_c123' => 'PATTERN: C1 C2 C3 (+/- = with/against trend; s m L = small/medium/large body; T/C = long trend-side/counter-side wick)',
    'pat_c45' => 'PATTERN: C4 C5', 'pat_c345' => 'PATTERN: C3 | C4 C5', 'pat_dir_target' => 'PATTERN: setup type / C5 shape',
];
$isPat = function ($f) { return strpos($f, 'pat_') === 0; };

// ---- buckets and ranking
$tables = []; $rank = []; $patCheck = [];
foreach ($featList as $f) {
    $b = [];
    foreach ($trades as $t) {
        $k = $t['f'][$f];
        if (!isset($b[$k])) $b[$k] = ['c' => [0, 0, 0], 'p' => [[0, 0, 0], [0, 0, 0]]];
        $b[$k]['c'][$t['ci']]++; $b[$k]['p'][$t['ts'] < $splitTs ? 0 : 1][$t['ci']]++;
    }
    $good = 0; foreach ($b as $v) if (array_sum($v['c']) >= $minN) $good++;
    if ($good < 2) continue;
    $chi = 0.0; $df = 0;
    foreach ($b as $v) { $n = array_sum($v['c']); if ($n >= $minN && $baseD > 0 && $baseD < 1) { $chi += pow($v['c'][0] - $n * $baseD, 2) / ($n * $baseD * (1 - $baseD)); $df++; } }
    $df = max(1, $df - 1);
    $rank[$f] = ($chi - $df) / sqrt(2 * $df);
    if ($isPat($f)) {                                           // pick patterns on OLD data, check on NEW data
        $cand = [];
        foreach ($b as $k => $v) { $n0 = array_sum($v['p'][0]); if ($n0 >= $minN) $cand[$k] = $v['p'][0][0] / $n0; }
        arsort($cand); $top = array_slice(array_keys($cand), 0, 5, true);
        asort($cand);  $bot = array_slice(array_keys($cand), 0, 5, true);
        $agg = function ($keys) use ($b) { $d = 0; $n = 0; foreach ($keys as $k) { $d += $b[$k]['p'][1][0]; $n += array_sum($b[$k]['p'][1]); } return [$d, $n]; };
        $patCheck[$f] = ['top' => $top, 'bot' => $bot, 'topT' => $agg($top), 'botT' => $agg($bot)];
    }
    $tables[$f] = $b;
}
arsort($rank);

// ---------------------------------------------------------------- similarity (walk-forward k-nearest-neighbours)
$simRows = []; $simNote = '';
$dims = $N ? count($trades[0]['v']) : 0;
if ($N >= 600) {
    $mean = array_fill(0, $dims, 0.0); $sd = array_fill(0, $dims, 0.0);
    foreach ($trades as $t) for ($d = 0; $d < $dims; $d++) $mean[$d] += $t['v'][$d];
    for ($d = 0; $d < $dims; $d++) $mean[$d] /= $N;
    foreach ($trades as $t) for ($d = 0; $d < $dims; $d++) $sd[$d] += pow($t['v'][$d] - $mean[$d], 2);
    for ($d = 0; $d < $dims; $d++) $sd[$d] = max(1e-9, sqrt($sd[$d] / $N));
    $V = []; $TE = []; $TS = []; $DD = [];
    foreach ($trades as $i => $t) {
        $z = [];
        for ($d = 0; $d < $dims; $d++) $z[$d] = max(-3.0, min(3.0, ($t['v'][$d] - $mean[$d]) / $sd[$d]));
        $V[$i] = $z; $TE[$i] = $t['te']; $TS[$i] = $t['ts']; $DD[$i] = $t['ci'] === 0 ? 1 : 0;
    }
    $warm = 400;
    for ($i = $warm; $i < $N; $i += $step) {
        $q = $V[$i]; $tsq = $TS[$i];
        $bd = []; $bc = []; $worst = INF; $worstIx = -1; $cntN = 0;
        for ($j = 0; $j < $i; $j++) {
            if ($TE[$j] > $tsq) continue;                       // result not known yet at that moment
            $v = $V[$j]; $s = 0.0;
            for ($d = 0; $d < $dims; $d++) { $df = $q[$d] - $v[$d]; $s += $df * $df; if ($s > $worst) break; }
            if ($s > $worst) continue;
            if ($cntN < $K) {
                $bd[$cntN] = $s; $bc[$cntN] = $DD[$j]; $cntN++;
                if ($cntN === $K) { $worst = max($bd); $worstIx = array_search($worst, $bd, true); }
            } else {
                $bd[$worstIx] = $s; $bc[$worstIx] = $DD[$j];
                $worst = max($bd); $worstIx = array_search($worst, $bd, true);
            }
        }
        if ($cntN < $K) continue;
        $simRows[] = [array_sum($bc) / $K, $trades[$i]['ci'], $trades[$i]['ts']];
    }
    usort($simRows, function ($a, $b) { return $a[0] <=> $b[0]; });
} else { $simNote = 'Need at least 600 resolved trades for the similarity test.'; }
$nSim = count($simRows);
$quint = [];
if ($nSim >= 50) {
    $qn = 5;
    for ($qi = 0; $qi < $qn; $qi++) {
        $a = (int)floor($qi * $nSim / $qn); $b = (int)floor(($qi + 1) * $nSim / $qn);
        $c = [0, 0, 0]; $sp = 0.0;
        for ($i = $a; $i < $b; $i++) { $c[$simRows[$i][1]]++; $sp += $simRows[$i][0]; }
        $n = $b - $a; $quint[] = ['n' => $n, 'pred' => $sp / max(1, $n), 'c' => $c];
    }
}
?><!doctype html>
<html><head><meta charset="utf-8"><title>Upgrade V2 Pattern Explorer</title>
<style>
body{font:14px Arial;margin:24px;background:#fafafa;color:#222}
h2{margin:0 0 4px} h3{margin:30px 0 8px} h4{margin:20px 0 6px} .sub{color:#666;margin-bottom:12px}
form{background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 14px;margin-bottom:14px}
form label{margin-right:14px;font-size:13px;display:inline-block;margin-bottom:4px} input{padding:5px;margin-left:4px} button{padding:6px 14px}
.card{display:inline-block;background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 16px;margin:0 10px 10px 0;min-width:150px;vertical-align:top}
.card b{display:block;font-size:22px} .card small{color:#666}
table{border-collapse:collapse;background:#fff} th,td{border:1px solid #ddd;padding:5px 9px;font-size:13px;text-align:right}
th{background:#222;color:#fff} td.k,th.k{text-align:left}
.bar{position:relative;width:150px;height:12px;background:#eee;border-radius:6px;display:inline-block;vertical-align:middle}
.bar i{position:absolute;top:0;bottom:0;border-radius:6px;background:#90caf9}
.bar u{position:absolute;top:-2px;bottom:-2px;width:2px;background:#c62828}
.good{background:#e6f6e6;color:#1b7f3b;font-weight:bold}.bad{background:#fde8e8;color:#b00020;font-weight:bold}.mid{color:#b26a00}.na{color:#999}.muted{color:#777;font-size:12px;font-weight:normal}
.note{background:#fff3cd;border:1px solid #e6d28a;padding:8px 10px;margin:10px 0;font-size:13px}
.neg{color:#b00020}
.tag{font-size:11px;background:#eee;border-radius:4px;padding:1px 6px;color:#555;margin-left:6px}
</style></head><body>
<div class="sub" style="margin-bottom:6px">View: <a href="?">Candle &amp; rule lab</a> | <b>Pattern explorer (news, sequence, patterns, look-alikes)</b> | <a href="?view=scan&amp;budget=40">Entry-path scanner (one-off, adds consolidation / streak data)</a> | <a href="?view=adv">Advanced statistics (research-grade)</a></div>
<h2>Pattern explorer - news, sequence, candle patterns and "seen it before"</h2>
<div class="sub">Everything here is known when the signal is generated. Direct-only break-even at payout <?= $h($payout) ?> is <b><?= $pct($be) ?></b>. Read-only; times IST.</div>
<form method="get">
  <input type="hidden" name="view" value="explore">
  <label>Payout <input name="payout" size="4" value="<?= $h($payout) ?>"></label>
  <label>Min trades per bucket <input name="min_n" size="4" value="<?= $h($minN) ?>"></label>
  <label>Split date <input type="date" name="split" value="<?= $h($split) ?>" title="old = before, new = from this date"></label>
  <label>Look-alikes K <input name="k" size="3" value="<?= $h($K) ?>"></label>
  <label>Test every n-th trade <input name="step" size="2" value="<?= $h($step) ?>"></label>
  <label>Detail tables for top <input name="show" size="2" value="<?= $h($showTop) ?>"></label>
  <button>Analyse</button>
</form>
<?php if ($err): ?><div class="note">SQL error: <?= $h($err) ?></div><?php endif; ?>
<?php if (!$newsOk): ?><div class="note">Table <code>economic_events</code> could not be read - the news sections are skipped.</div><?php endif; ?>
<?php if ($dupSkipped): ?><div class="note"><?= $h($dupSkipped) ?> duplicate rows ignored (same pair and signal time).</div><?php endif; ?>
<div>
  <div class="card">resolved trades<b><?= $h($N) ?></b><small>old: <?= array_sum($pb[0]) ?> | new: <?= array_sum($pb[1]) ?></small></div>
  <div class="card">Direct wins<b><?= $pct($baseD) ?></b><small>old <?= $pct($bP[0]) ?> | new <?= $pct($bP[1]) ?></small></div>
  <div class="card">break-even<b><?= $pct($be) ?></b><small>Direct-only</small></div>
</div>

<h3>1. Which of these things matter? (ranking, z &ge; 3 = not luck)</h3>
<table><tr><th class="k">property</th><th>z (Direct share)</th><th class="k">meaning</th></tr>
<?php foreach ($rank as $f => $z): ?>
<tr><td class="k"><?= $h($titles[$f] ?? $f) ?></td><td><b><?= number_format($z, 1) ?></b></td>
<td class="k <?= $z >= 3 ? 'good' : ($z >= 1.5 ? 'mid' : 'na') ?>"><?= $z >= 3 ? 'clearly changes the Direct share' : ($z >= 1.5 ? 'maybe' : 'noise') ?></td></tr>
<?php endforeach; ?></table>
<div class="sub" style="margin-top:6px">Pattern properties have many buckets, so their z is easily inflated by luck - use the old-vs-new check in section 2 for them.</div>

<h3>2. Do the best-looking candle patterns repeat? (picked on OLD data, checked on NEW data)</h3>
<?php if (!$patCheck): ?><div class="note">No pattern has enough trades yet.</div><?php else: ?>
<table><tr><th class="k">pattern family</th><th class="k">group</th><th class="k">patterns (old-data Direct % in brackets)</th><th>new trades</th><th>new Direct %</th><th>95% range</th><th class="k">verdict</th></tr>
<?php foreach ($patCheck as $f => $pc): foreach ([['top', 'topT', 'BEST 5 in old data'], ['bot', 'botT', 'WORST 5 in old data']] as [$kk, $tk, $lbl]):
      [$d, $n] = $pc[$tk]; [$lo, $hi] = wilson($d, $n); $rate = $n ? $d / $n : null;
      $names = []; foreach ($pc[$kk] as $k) { $v = $tables[$f][$k]; $names[] = $k . ' (' . $pct($v['p'][0][0] / max(1, array_sum($v['p'][0])), 0) . ')'; }
      if ($n < 30) { $vd = 'too few'; $vc = 'na'; }
      elseif ($kk === 'top') { $vd = $lo > $be ? 'held - real' : ($rate > $be ? 'above break-even, not proven' : 'did NOT hold'); $vc = $lo > $be ? 'good' : ($rate > $be ? 'mid' : 'bad'); }
      else { $vd = $hi < $be ? 'worst stayed worst' : ($rate < $baseD ? 'still weak, not proven' : 'recovered'); $vc = $hi < $be ? 'good' : ($rate < $baseD ? 'mid' : 'bad'); } ?>
<tr><td class="k"><?= $h($titles[$f] ?? $f) ?></td><td class="k"><?= $h($lbl) ?></td><td class="k"><?= $h(implode('; ', $names)) ?></td><td><?= $n ?></td><td><b><?= $pct($rate) ?></b></td><td><?= $n ? $pct($lo) . ' – ' . $pct($hi) : '—' ?></td><td class="k <?= $vc ?>"><?= $vd ?></td></tr>
<?php endforeach; endforeach; ?></table>
<div class="sub" style="margin-top:6px">If the "best" patterns fall back to roughly the overall new rate, they were luck. A real pattern effect keeps the best above and the worst below.</div>
<?php endif; ?>

<h3>3. "Have we seen this before?" - look-alike trades vote</h3>
<?php if ($simNote): ?><div class="note"><?= $h($simNote) ?></div>
<?php elseif (!$quint): ?><div class="note">Not enough trades for the similarity test.</div>
<?php else: ?>
<div class="sub">For each tested trade the <?= $h($K) ?> most similar <b>earlier, already finished</b> trades (14 candle/volatility measures) vote: their Direct-win share is the prediction. Trades are then sorted by that prediction into five groups.
If look-alikes carry information, the actual Direct rate must climb from group 1 to group 5. <?= $h($nSim) ?> trades tested (every <?= $h($step) ?>nd trade after the first 400).</div>
<table><tr><th class="k">group</th><th>trades</th><th>look-alikes predicted</th><th>ACTUAL Direct %</th><th>95% range</th><th>MTG1 %</th><th>loss %</th><th>Direct-only EV/trade</th><th class="k">vs break-even</th></tr>
<?php foreach ($quint as $i => $g): [$lo, $hi] = wilson($g['c'][0], $g['n']); $r = $g['n'] ? $g['c'][0] / $g['n'] : null; ?>
<tr><td class="k"><?= $i + 1 ?><?= $i === 0 ? ' (look-alikes lost most)' : ($i === 4 ? ' (look-alikes won most)' : '') ?></td><td><?= $g['n'] ?></td><td><?= $pct($g['pred']) ?></td>
    <td><b><?= $pct($r) ?></b></td><td><?= $pct($lo) ?> – <?= $pct($hi) ?></td><td><?= $pct($g['n'] ? $g['c'][1] / $g['n'] : null) ?></td><td><?= $pct($g['n'] ? $g['c'][2] / $g['n'] : null) ?></td>
    <td class="<?= $evDirect($g['c'][0], $g['c'][1], $g['c'][2]) >= 0 ? 'good' : 'bad' ?>"><?= number_format($evDirect($g['c'][0], $g['c'][1], $g['c'][2]), 3) ?></td>
    <td class="k <?= $lo > $be ? 'good' : ($hi < $be ? 'bad' : 'mid') ?>"><?= $lo > $be ? 'edge' : ($hi < $be ? 'below' : 'inconclusive') ?></td></tr>
<?php endforeach; ?></table>
<?php $g1 = $quint[0]; $g5 = $quint[count($quint) - 1]; $d1 = $g1['n'] ? $g1['c'][0] / $g1['n'] : 0; $d5 = $g5['n'] ? $g5['c'][0] / $g5['n'] : 0;
      $se = sqrt($d1 * (1 - $d1) / max(1, $g1['n']) + $d5 * (1 - $d5) / max(1, $g5['n'])); $zz = $se > 0 ? ($d5 - $d1) / $se : 0; ?>
<div class="note"><b>Verdict:</b> group 5 minus group 1 = <?= number_format(100 * ($d5 - $d1), 1) ?> points (z = <?= number_format($zz, 1) ?>).
<?= $zz >= 3 ? 'Similarity carries real information - the top group is worth studying as a filter.' : ($zz >= 1.5 ? 'A weak hint only; not strong enough to trade on.' : 'No information: trades that look like past winners win no more often than trades that look like past losers.') ?></div>
<?php endif; ?>

<h3>4. Detail tables (top <?= $h($showTop) ?> by signal strength)</h3>
<div class="sub">Train % / Test % = Direct share in the old / new period (split <?= $h($split) ?>). "stable" = on the same side of that period's average in both. Pattern tables show the 10 best and 10 worst patterns with at least <?= $h($minN) ?> trades.</div>
<?php $shown = 0; foreach ($rank as $f => $z): if (++$shown > $showTop) break; $b = $tables[$f];
      if ($isPat($f)) { uasort($b, function ($x, $y) { return ($y['c'][0] / max(1, array_sum($y['c']))) <=> ($x['c'][0] / max(1, array_sum($x['c']))); });
          $b = array_filter($b, function ($v) use ($minN) { return array_sum($v['c']) >= $minN; });
          if (count($b) > 20) $b = array_slice($b, 0, 10, true) + array_slice($b, -10, 10, true); }
      else uksort($b, function ($a, $c) { return strnatcmp($a, $c); }); ?>
<h4><?= $h($titles[$f] ?? $f) ?> <span class="tag">z = <?= number_format($z, 1) ?></span></h4>
<table><tr><th class="k">bucket</th><th>trades</th><th>Direct</th><th>MTG1</th><th>loss</th><th>Direct %</th><th>95% range</th><th>vs break-even</th><th>Train %</th><th>Test %</th><th>Direct-only EV</th><th class="k">stable?</th></tr>
<?php foreach ($b as $k => $v): $c = $v['c']; $n = array_sum($c); [$lo, $hi] = wilson($c[0], $n);
      $p0n = array_sum($v['p'][0]); $p1n = array_sum($v['p'][1]);
      $tr = $p0n ? $v['p'][0][0] / $p0n : null; $te = $p1n ? $v['p'][1][0] / $p1n : null;
      if ($p0n < 15 || $p1n < 15) { $st = 'few trades'; $sc = 'na'; }
      elseif (($tr > $bP[0]) === ($te > $bP[1])) { $st = $tr > $bP[0] ? 'stable (better)' : 'stable (worse)'; $sc = $tr > $bP[0] ? 'good' : 'bad'; }
      else { $st = 'flips'; $sc = 'mid'; } ?>
<tr><td class="k"><?= $h($k) ?></td><td><?= $n ?></td><td><?= $c[0] ?></td><td><?= $c[1] ?></td><td><?= $c[2] ?></td>
    <td class="<?= $n < $minN ? 'na' : '' ?>"><b><?= $pct($n ? $c[0] / $n : null) ?></b></td><td><?= $pct($lo) ?> – <?= $pct($hi) ?></td>
    <td style="text-align:left"><span class="bar"><i style="left:<?= round(100 * $lo, 1) ?>%;width:<?= max(1, round(100 * ($hi - $lo), 1)) ?>%"></i><u style="left:<?= round(100 * $be, 1) ?>%"></u></span></td>
    <td><?= $pct($tr) ?></td><td><?= $pct($te) ?></td>
    <td class="<?= $evDirect($c[0], $c[1], $c[2]) >= 0 ? '' : 'neg' ?>"><?= number_format($evDirect($c[0], $c[1], $c[2]), 3) ?></td><td class="k <?= $sc ?>"><?= $st ?></td></tr>
<?php endforeach; ?></table>
<?php endforeach; ?>
</body></html>
<?php exit; endif;

$payout   = max(0.1, min(2.0, (float)($_GET['payout'] ?? 0.85)));
$mtg      = max(0.0, min(10.0, (float)($_GET['mtg'] ?? 2.0)));
$minN     = max(10, min(2000, (int)($_GET['min_n'] ?? 40)));
$maxRules = max(1, min(15, (int)($_GET['rules'] ?? 6)));
$showTop  = max(1, min(60, (int)($_GET['show'] ?? 10)));
$combos   = !empty($_GET['combos']);       // two-property rules are opt-in (slower)
$beDirect = 1 / (1 + $payout);                       // Direct-only break-even (stop after the first candle)

$evDirect = function (int $d, int $m, int $l) use ($payout) { $n = $d + $m + $l; return $n ? ($d * $payout - ($m + $l)) / $n : 0.0; };
$evFull   = function (int $d, int $m, int $l) use ($payout, $mtg) { $n = $d + $m + $l; return $n ? ($d * $payout + $m * (-1 + $mtg * $payout) - $l * (1 + $mtg)) / $n : 0.0; };

// ---- load every resolved trade with its 5 setup candles ----
$sql = "SELECT p.pair_name AS pr, p.signal_generation_ist AS t, p.signal_evaluation AS e, p.trade_direction AS dir,
               p.price_target AS tg, p.trade_result AS res, p.reason AS why,
               r.O1,r.H1,r.L1,r.C1, r.O2,r.H2,r.L2,r.C2, r.O3,r.H3,r.L3,r.C3, r.O4,r.H4,r.L4,r.C4, r.O5,r.H5,r.L5,r.C5
        FROM prediction_trade_data p
        JOIN raw_trade_data r ON r.id = p.raw_trade_id
        WHERE p.trade_result IN ('win','loss')
        ORDER BY p.signal_generation_ist, p.raw_trade_id";
$raw = []; $err = null;
if ($res = $conn->query($sql)) { while ($x = $res->fetch_assoc()) $raw[] = $x; $res->free(); } else { $err = $conn->error; }

// ---- numeric property definitions: key => [label, group] ----
$numDefs = [
    'dist'    => ['Target distance from entry (avg ranges)', 'context'],
    'vol'     => ['Volatility regime (avg range vs pair median)', 'context'],
    'trend'   => ['Trend strength |C3 close - C1 open| / avg', 'trend'],
    'acc12'   => ['Acceleration: C2 body / C1 body (max 5)', 'trend'],
    'acc23'   => ['Acceleration: C3 body / C2 body (max 5)', 'trend'],
    'body3'   => ['C3 body / C3 range', 'C3 shape'],
    'c3loc'   => ['C3 close location in its range (1 = at trend extreme)', 'C3 shape'],
    'wtf3'    => ['C3 trend-side wick / C3 range', 'C3 shape'],
    'wcf3'    => ['C3 counter-side wick / C3 range', 'C3 shape'],
    'depth'   => ['Pullback depth / C3 range', 'pullback'],
    'pullrel' => ['C4 body / C3 body', 'pullback'],
    'retr'    => ['Retracement of C3 body by last pullback close', 'pullback'],
    'gap34'   => ['Gap C3 close to C4 open (trend direction, avg ranges)', 'pullback'],
    'bf4'     => ['C4 body / C4 range', 'C4 shape'],
    'wtf4'    => ['C4 trend-side wick / C4 range', 'C4 shape'],
    'wcf4'    => ['C4 counter-side wick / C4 range', 'C4 shape'],
    'r4'      => ['C4 range / avg', 'C4 shape'],
    'r5'      => ['C5 range / avg', 'C5 shape'],
    'c5dir'   => ['C5 body signed in trend direction / avg (negative = pullback continues)', 'C5 shape'],
    'touch50' => ['Pullback touched the 50% level of C3 range (1 = yes, 0 = no = "weak" setup)', 'pullback'],
];
for ($i = 1; $i <= 5; $i++) {
    $numDefs["b$i"]  = ["C$i body / avg range", "C$i shape"];
    $numDefs["wt$i"] = ["C$i trend-side wick / avg range", "C$i shape"];
    $numDefs["wc$i"] = ["C$i counter-side wick / avg range", "C$i shape"];
}
// ---- entry-path context (written by mtg_lab.php?view=scan): streak / exhaustion / 1h-5h trend / day-range position ----
$ctxLabels = [
    'st_len' => 'Streak: candles that broke the target', 'st_span' => 'Streak: candles from signal to trigger',
    'st_move' => 'Streak: total move (avg ranges)', 'st_beyond' => 'Streak: how far the close is beyond the target',
    'st_lastbody' => 'Streak: trigger candle body / avg', 'st_bodyratio' => 'Streak: last body / first body (<1 = fading)',
    'st_meanbody' => 'Streak: average body / avg', 'st_range_last' => 'Streak: trigger candle range / avg',
    'st_cwick' => 'Streak: trigger candle wick WITH the streak (continuation)', 'st_rwick' => 'Streak: trigger candle wick TOWARD your bet (rejection)',
    'st_closeloc' => 'Streak: trigger close location (0 = at streak extreme)', 'atr12' => 'Last 12 candles average range / avg',
    'gap_t' => 'Trade candle open vs trigger close (bet direction)', 'ret1h' => 'Price change last 1 h (+ = in bet direction)',
    'ret5h' => 'Price change last 5 h (+ = in bet direction)', 'day_pos' => 'Position in day range (0 = at extreme in streak direction)',
    'day_ext' => 'Distance to day extreme in streak direction (avg ranges)',
    'pre_w12' => 'Consolidation: range of the 12 candles before the setup (avg ranges)', 'pre_w24' => 'Consolidation: range of the 24 candles before the setup',
    'pre_w48' => 'Consolidation: range of the 48 candles before the setup', 'pre_er24' => 'Consolidation: efficiency ratio of prior 24 candles (1 = trend, 0 = chop)',
    'pre_flips24' => 'Consolidation: colour flips in prior 24 candles (share)', 'pre_comp' => 'Consolidation: prior 24-candle range vs the 48 before (<1 = squeeze)',
    'pre_brk3' => 'C3 close beyond the prior 24-candle range (>0 breakout, <0 inside range)', 'pre_pos24' => 'Where C3 closed in the prior 24-candle range (1 = at the extreme)',
    'sd20' => 'Std deviation of the 20 closes before the setup / avg', 'ma50_dist' => 'Distance of price to 50-candle average (+ = bet side)',
    'ma20_slope' => 'Slope of 20-candle average over 1 h (+ = bet side)',
    'er48' => 'Regime: efficiency ratio of the prior 48 candles (1 = trend, 0 = chop)', 'er96' => 'Regime: efficiency ratio of the prior 96 candles (~8 h)',
    'chop14' => 'Regime: Choppiness index 14 (high = range-bound, low = trending)', 'vr4' => 'Regime: variance ratio q=4 (<1 mean-reverting, >1 trending)',
    'vr8' => 'Regime: variance ratio q=8 (<1 mean-reverting, >1 trending)', 'atr_pct' => 'Regime: ATR(14) percentile vs the last 100 candles',
    'rv_ratio' => 'Regime: volatility last 12 candles vs last 96 (<1 calming, >1 heating up)', 'htf_dir3' => 'Regime: last 3 hours vs your bet (+3 = all with, -3 = all against)',
    'day_mean_dist' => 'Distance of price to the day average / avg (+ = bet side)', 'donch_pos48' => 'Position in the 48-candle range (0 = at the extreme in streak direction)',
    'range_touch48' => 'Range-bound quality: tests of the prior 48-candle range edges per candle',
    'rsi14' => 'RSI(14) at trigger, bet-oriented (low = exhausted in streak direction)', 'rsi7' => 'RSI(7) at trigger, bet-oriented (low = exhausted)',
    'stoch14' => 'Stochastic %K(14) at trigger, bet-oriented (low = exhausted)', 'bb_pctb' => 'Bollinger %B(20,2) at trigger, bet-oriented (<0 = outside the band, streak side)',
    'bb_width' => 'Bollinger band width / avg range', 'macd_h' => 'MACD histogram (12,26,9) / avg, + = momentum in bet direction',
    'macd_slope' => 'MACD histogram change over 3 candles, + = momentum turning to bet side', 'adx14' => 'ADX(14) trend strength (higher = stronger trend)',
    'di_diff' => '+DI minus -DI (14), + = bet side stronger', 'cci20' => 'CCI(20) / 100, + = bet side (negative = stretched against the bet)',
    'roc10' => 'Rate of change 10 candles / avg, + = in bet direction', 'ema50_dist' => 'Distance to EMA50 / avg (+ = bet side of the average)',
    'ema100_dist' => 'Distance to EMA100 / avg (+ = bet side)', 'rsi14_c3' => 'RSI(14) at C3 close (before the pullback), bet-oriented',
];
$regCols = ['er48', 'er96', 'chop14', 'vr4', 'vr8', 'atr_pct', 'rv_ratio', 'htf_dir3', 'day_mean_dist', 'donch_pos48', 'range_touch48', 'pre_er24', 'pre_comp', 'pre_flips24', 'pre_w24', 'pre_w48', 'pre_brk3', 'adx14'];
$indCols = ['rsi14', 'rsi7', 'stoch14', 'bb_pctb', 'bb_width', 'macd_h', 'macd_slope', 'adx14', 'di_diff', 'cci20', 'roc10', 'ema50_dist', 'ema100_dist', 'rsi14_c3'];
$ctxMap = []; $ctxCols = []; $ctxMissing = 0; $useCtx = false; $hasNx = false; $ctxN = 0; $ctxAgree = 0; $ctxN2 = 0; $ctxAgree2 = 0;
$ctxFile = __DIR__ . '/entry_context.csv';
if (empty($_GET['noctx']) && is_file($ctxFile) && ($fh = fopen($ctxFile, 'r'))) {
    $hdr = fgetcsv($fh, 0, ',', '"', '');
    if (is_array($hdr) && count($hdr) > 3) {
        $ctxCols = array_slice($hdr, 3);
        while (($d = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if (count($d) !== count($hdr)) continue;
            $ctxMap[$d[0] . '|' . $d[1]] = ['cls' => $d[2], 'v' => array_map('floatval', array_slice($d, 3))];
        }
    }
    fclose($fh);
    $hasNx = in_array('nx1', $ctxCols, true);
    if (count($ctxMap) >= 50) { $useCtx = true; foreach ($ctxCols as $c) if (strpos($c, 'nx') !== 0) $numDefs[$c] = [$ctxLabels[$c] ?? $c, in_array($c, $regCols, true) ? 'regime' : (in_array($c, $indCols, true) ? 'indicator' : (strpos($c, 'pre_') === 0 || in_array($c, ['sd20', 'ma50_dist', 'ma20_slope'], true) ? 'consolidation' : 'entry path'))]; }
}
$numKeys = array_keys($numDefs);

// ---- numeric features per trade ----
$trades = []; $pairAvg = []; $seen = []; $dupSkipped = 0;
foreach ($raw as $x) {
    $dk = $x['pr'] . '|' . $x['t'];                    // same pair + same signal time = duplicate row; count it once
    if (isset($seen[$dk])) { $dupSkipped++; continue; }
    $seen[$dk] = true;
    $c = [];
    for ($i = 1; $i <= 5; $i++) $c[$i] = ['O' => (float)$x["O$i"], 'H' => (float)$x["H$i"], 'L' => (float)$x["L$i"], 'C' => (float)$x["C$i"]];
    $avg = (($c[1]['H'] - $c[1]['L']) + ($c[2]['H'] - $c[2]['L']) + ($c[3]['H'] - $c[3]['L'])) / 3.0;
    $r3  = $c[3]['H'] - $c[3]['L'];
    $b3  = abs($c[3]['C'] - $c[3]['O']);
    if ($avg <= 0 || $r3 <= 0 || $b3 <= 0) continue;
    $up = $x['dir'] === 'UP'; $sg = $up ? 1 : -1;
    $twoPull = ($up && $c[5]['C'] < $c[5]['O']) || (!$up && $c[5]['C'] > $c[5]['O']);
    $last = $twoPull ? 5 : 4;
    $tgt = (float)$x['tg'];

    $bd = $wt = $wc = $rg = [];
    for ($i = 1; $i <= 5; $i++) {
        $rg[$i] = $c[$i]['H'] - $c[$i]['L'];
        $bd[$i] = abs($c[$i]['C'] - $c[$i]['O']);
        $top = max($c[$i]['O'], $c[$i]['C']); $bot = min($c[$i]['O'], $c[$i]['C']);
        $wt[$i] = $up ? $c[$i]['H'] - $top : $bot - $c[$i]['L'];
        $wc[$i] = $up ? $bot - $c[$i]['L'] : $c[$i]['H'] - $top;
    }
    $dist = ($up ? $c[5]['C'] - $tgt : $tgt - $c[5]['C']) / $avg;
    if ($up) { $ext = $twoPull ? min($c[4]['L'], $c[5]['L']) : $c[4]['L']; $depth = ($c[3]['C'] - $ext) / $r3; }
    else     { $ext = $twoPull ? max($c[4]['H'], $c[5]['H']) : $c[4]['H']; $depth = ($ext - $c[3]['C']) / $r3; }

    $num = [
        'dist' => $dist, 'vol' => $avg,
        'trend' => abs($c[3]['C'] - $c[1]['O']) / $avg,
        'acc12' => $bd[1] > 0 ? min(5.0, $bd[2] / $bd[1]) : 5.0,
        'acc23' => $bd[2] > 0 ? min(5.0, $bd[3] / $bd[2]) : 5.0,
        'body3' => $b3 / $r3,
        'c3loc' => $up ? ($c[3]['C'] - $c[3]['L']) / $r3 : ($c[3]['H'] - $c[3]['C']) / $r3,
        'wtf3' => $wt[3] / $r3, 'wcf3' => $wc[3] / $r3,
        'depth' => $depth, 'pullrel' => $bd[4] / $b3,
        'retr' => ($c[3]['C'] - $c[$last]['C']) * $sg / $b3,
        'gap34' => ($c[4]['O'] - $c[3]['C']) * $sg / $avg,
        'bf4' => $rg[4] > 0 ? $bd[4] / $rg[4] : 0.0,
        'wtf4' => $rg[4] > 0 ? $wt[4] / $rg[4] : 0.0, 'wcf4' => $rg[4] > 0 ? $wc[4] / $rg[4] : 0.0,
        'r4' => $rg[4] / $avg, 'r5' => $rg[5] / $avg,
        'c5dir' => ($c[5]['C'] - $c[5]['O']) * $sg / $avg,
        'touch50' => ($up ? $ext <= ($c[3]['H'] + $c[3]['L']) / 2 : $ext >= ($c[3]['H'] + $c[3]['L']) / 2) ? 1.0 : 0.0,
    ];
    for ($i = 1; $i <= 5; $i++) { $num["b$i"] = $bd[$i] / $avg; $num["wt$i"] = $wt[$i] / $avg; $num["wc$i"] = $wc[$i] / $avg; }

    // class: D = direct win, M = needed MTG1, L = loss
    $cls = $x['res'] === 'loss' ? 'L' : (stripos((string)$x['why'], 'MTG1') !== false ? 'M' : 'D');
    $nxv = [];
    if ($useCtx) {                                      // add the entry-path numbers; trades without them (or with a different result) are left out
        $cx = $ctxMap[$dk] ?? null;
        if (!$cx || $cx['cls'] !== $cls) { $ctxMissing++; continue; }
        foreach ($ctxCols as $ci2 => $cn) { if (strpos($cn, 'nx') === 0) $nxv[(int)substr($cn, 2)] = (int)$cx['v'][$ci2]; else $num[$cn] = $cx['v'][$ci2]; }
        if ($hasNx) {                                   // self-check: the candle colours must reproduce the stored result
            $ctxN++; if (($cls === 'D') === (($nxv[1] ?? -1) === 1)) $ctxAgree++;
            if ($cls !== 'D') { $ctxN2++; if (($cls === 'M') === (($nxv[2] ?? -1) === 1)) $ctxAgree2++; }
        }
    }

    // candles from signal to break (known when the trade is placed). Direct: eval = trade candle; MTG1/loss: eval = 2nd candle.
    $ts = strtotime($x['t']); $te = strtotime($x['e']);
    $span = $te ? (int)round((($te - ($cls === 'D' ? 300 : 600)) - $ts) / 300) + 1 : null;

    $trades[] = [
        'ts' => $ts, 'te' => $te ?: $ts, 'date' => substr($x['t'], 0, 10), 't' => $x['t'], 'pair' => $x['pr'], 'cls' => $cls, 'dir' => $x['dir'], 'tgt' => $tgt,
        'num' => $num, 'nx' => $nxv, 'span' => $span, 'pull' => $twoPull ? 2 : 1,
        'case' => trim((string)(explode(' ', (string)$x['why'])[1] ?? '')) ?: 'unknown',
    ];
    $pairAvg[$x['pr']][] = $avg;
}
unset($raw);
$N = count($trades);

// ---- extra numeric properties that are not in the 5 candles: news proximity and sequence (earlier finished trades only) ----
$evT = []; $evI = [];
if ($res = $conn->query("SELECT impact, event_time FROM economic_events WHERE impact >= 2 AND TIME(event_time) <> '00:00:00' ORDER BY event_time")) {
    while ($x = $res->fetch_assoc()) { $evT[] = strtotime($x['event_time']); $evI[] = (int)$x['impact']; }
    $res->free();
}
$nEv = count($evT);
$sameTsN = []; foreach ($trades as $t) $sameTsN[$t['ts']] = ($sameTsN[$t['ts']] ?? 0) + 1;
$byPairL = []; $byDayL = [];
foreach ($trades as &$t) {
    $ts = $t['ts'];
    if ($nEv > 0) {
        $lo = 0; $hi = $nEv; while ($lo < $hi) { $mid = ($lo + $hi) >> 1; if ($evT[$mid] <= $ts) $lo = $mid + 1; else $hi = $mid; }
        $cap = 720.0;
        $t['num']['nw_prev'] = $lo > 0 ? min($cap, ($ts - $evT[$lo - 1]) / 60) : $cap;
        $t['num']['nw_next'] = $lo < $nEv ? min($cap, ($evT[$lo] - $ts) / 60) : $cap;
        $p3 = $cap; for ($j = $lo - 1; $j >= 0 && $ts - $evT[$j] <= 43200; $j--) if ($evI[$j] == 3) { $p3 = ($ts - $evT[$j]) / 60; break; }
        $n3 = $cap; for ($j = $lo; $j < $nEv && $evT[$j] - $ts <= 43200; $j++) if ($evI[$j] == 3) { $n3 = ($evT[$j] - $ts) / 60; break; }
        $t['num']['nw_prev3'] = $p3; $t['num']['nw_next3'] = $n3;
    }
    $pl = $byPairL[$t['pair']] ?? [];
    $t['num']['gap_prev'] = $pl ? min(2880.0, ($ts - end($pl)['ts']) / 60) : 2880.0;
    $nt = 0; foreach ($pl as $e) if ($e['date'] === $t['date']) $nt++;
    $t['num']['nth_today'] = (float)$nt;
    $t['num']['same_ts'] = (float)$sameTsN[$ts];
    $net = 0; foreach ($byDayL[$t['date']] ?? [] as $e) if ($e['te'] <= $ts) $net += $e['cls'] === 'L' ? -1 : 1;
    $t['num']['day_net'] = (float)$net;
    $rec = ['ts' => $ts, 'te' => $t['te'], 'date' => $t['date'], 'cls' => $t['cls']];
    $byPairL[$t['pair']][] = $rec; $byDayL[$t['date']][] = $rec;
}
unset($t);
if ($nEv > 0) {
    $numDefs['nw_prev']  = ['News: minutes since the last impact 2-3 event (720 = none in 12 h)', 'news'];
    $numDefs['nw_next']  = ['News: minutes until the next impact 2-3 event (720 = none in 12 h)', 'news'];
    $numDefs['nw_prev3'] = ['News: minutes since the last impact-3 event (720 = none)', 'news'];
    $numDefs['nw_next3'] = ['News: minutes until the next impact-3 event (720 = none)', 'news'];
}
$numDefs['gap_prev']  = ['Sequence: minutes since the previous signal on this pair (2880 = none)', 'sequence'];
$numDefs['nth_today'] = ['Sequence: signals on this pair earlier the same day', 'sequence'];
$numDefs['same_ts']   = ['Sequence: pairs signalling in the same candle', 'sequence'];
$numDefs['day_net']   = ['Sequence: finished wins minus losses so far today (all pairs)', 'sequence'];
$numKeys = array_keys($numDefs);

// volatility regime = this setup's average range vs the pair's median (normalises JPY vs EUR pairs)
$pairMed = [];
foreach ($pairAvg as $p => $a) { sort($a); $pairMed[$p] = $a[(int)(count($a) / 2)]; }
foreach ($trades as &$t) { $t['num']['vol'] = $pairMed[$t['pair']] > 0 ? $t['num']['vol'] / $pairMed[$t['pair']] : 1.0; }
unset($t);

// ---- feature list (categorical + numeric) ----
$featMeta = [
    'case' => ['Setup type (target case)', 'signal'], 'hour' => ['Hour of day (IST)', 'signal'], 'dow' => ['Weekday', 'signal'],
    'pair' => ['Pair', 'signal'], 'quote' => ['Quote currency (last 3 letters of the pair)', 'signal'], 'base' => ['Base currency (first 3 letters)', 'signal'],
    'pull' => ['Pullback candles (1 = only C4, 2 = C4+C5)', 'signal'],
    'span' => ['Candles from signal to break', 'entry'],
];
foreach ($numDefs as $k => $d) $featMeta[$k] = $d;
$feats = array_keys($featMeta);                       // index in this list = feature id used in rules
$fid = array_flip($feats);

// quantile edges for numeric features (duplicates removed - wick features have many ties)
$edges = [];
foreach ($numKeys as $f) {
    $vals = array_column(array_column($trades, 'num'), $f); sort($vals);
    $cnt = count($vals); $e = [];
    if ($cnt >= 20) foreach ([0.2, 0.4, 0.6, 0.8] as $q) $e[] = $vals[(int)floor($q * ($cnt - 1))];
    $e = array_values(array_unique($e));
    $edges[$f] = $e;
}
$fmt = function ($v) { return abs($v) >= 100 ? number_format($v, 0) : number_format($v, 2); };
$binOf = function (string $f, array $t) use ($edges, $fmt) {
    switch ($f) {
        case 'case': return $t['case'];
        case 'hour': return sprintf('%02d:00', (int)substr($t['t'], 11, 2));
        case 'dow':  return date('N', $t['ts']) . ' ' . date('D', $t['ts']);
        case 'pair': return $t['pair'];
        case 'quote': return substr($t['pair'], 3, 3);
        case 'base': return substr($t['pair'], 0, 3);
        case 'pull': return $t['pull'] . ' candle' . ($t['pull'] > 1 ? 's' : '');
        case 'span':
            $s = $t['span']; if ($s === null) return 'unknown';
            return $s <= 6 ? '06' : ($s == 7 ? '07' : ($s <= 9 ? '08-09' : ($s <= 14 ? '10-14' : ($s <= 24 ? '15-24' : '25+'))));
        default:
            $v = $t['num'][$f]; $e = $edges[$f]; if (!$e) return 'all';
            $k = 0; foreach ($e as $x) if ($v > $x) $k++;
            $lo = $k === 0 ? null : $e[$k - 1]; $hi = $k === count($e) ? null : $e[$k];
            $rng = $lo === null ? '≤ ' . $fmt($hi) : ($hi === null ? '> ' . $fmt($lo) : $fmt($lo) . '–' . $fmt($hi));
            return 'Q' . ($k + 1) . ' (' . $rng . ')';
    }
};
$labels = []; $bl = [];
foreach ($trades as $i => $t) { foreach ($feats as $f) { $l = $binOf($f, $t); $bl[$i][$f] = $l; $labels[$f][$l] = true; } }
$lidx = [];
foreach ($feats as $f) {
    $ls = array_keys($labels[$f] ?? []); natsort($ls); $ls = array_values($ls);
    $labels[$f] = $ls; $lidx[$f] = array_flip($ls);
}
$clsIdx = ['D' => 0, 'M' => 1, 'L' => 2];
foreach ($trades as $i => $t) {
    $b = []; $bi = [];
    foreach ($feats as $f) { $b[$f] = $bl[$i][$f]; $bi[$fid[$f]] = $lidx[$f][$bl[$i][$f]]; }
    $trades[$i]['b'] = $b; $trades[$i]['bi'] = $bi; $trades[$i]['ci'] = $clsIdx[$t['cls']];
}
unset($bl);

// ---- CSV: every trade with its features ----
if (!empty($_GET['csv']) && !$err) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mtg_lab_trades.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, array_merge(['signal_ist', 'pair', 'direction', 'class(D/M/L)', 'target', 'span_raw'], array_map(function ($k) { return $k . '_raw'; }, $numKeys)));
    foreach ($trades as $t) {
        $row = [$t['t'], $t['pair'], $t['dir'], $t['cls'], $t['tgt'], $t['span']];
        foreach ($numKeys as $k) $row[] = round($t['num'][$k], 4);
        fputcsv($o, $row);
    }
    fclose($o); exit;
}

// ---- baseline ----
$base = ['D' => 0, 'M' => 0, 'L' => 0];
foreach ($trades as $t) $base[$t['cls']]++;
$baseDirect = $N ? $base['D'] / $N : 0;
$baseMshare = ($base['D'] + $base['M']) ? $base['M'] / ($base['D'] + $base['M']) : 0;
$baseML = ($base['M'] + $base['L']) ? $base['M'] / ($base['M'] + $base['L']) : 0;      // after the 1st candle failed: how often does the 2nd one win?

// ---- split date (train = before, test = from) ----
$split = (isset($_GET['split']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['split'])) ? $_GET['split'] : '';
if ($split === '' && $N) { $split = date('Y-m-d', $trades[(int)floor(0.65 * ($N - 1))]['ts']); }
$splitTs = strtotime($split . ' 00:00:00');
$train = []; $test = [];
foreach ($trades as $t) { if ($t['ts'] < $splitTs) $train[] = $t; else $test[] = $t; }
$periodBase = [[0, 0, 0], [0, 0, 0]];
foreach ($trades as $t) $periodBase[$t['ts'] < $splitTs ? 0 : 1][$t['ci']]++;

$summ = function (array $set) use ($evDirect, $evFull) {
    $c = ['D' => 0, 'M' => 0, 'L' => 0]; foreach ($set as $t) $c[$t['cls']]++;
    $n = array_sum($c);
    return ['n' => $n, 'D' => $c['D'], 'M' => $c['M'], 'L' => $c['L'], 'dr' => $n ? $c['D'] / $n : null,
            'evd' => $evDirect($c['D'], $c['M'], $c['L']), 'evf' => $evFull($c['D'], $c['M'], $c['L'])];
};

// ---- per-feature tables (all / train / test) + importance ----
$tables = []; $rankD = []; $rankM = []; $rankML = []; $constant = [];
foreach ($feats as $f) {
    $b = [];
    foreach ($trades as $t) {
        $k = $t['b'][$f];
        if (!isset($b[$k])) $b[$k] = ['D' => 0, 'M' => 0, 'L' => 0, 'p' => [[0, 0, 0], [0, 0, 0]]];
        $b[$k][$t['cls']]++;
        $b[$k]['p'][$t['ts'] < $splitTs ? 0 : 1][$t['ci']]++;
    }
    uksort($b, function ($a, $c) { return strnatcmp($a, $c); });
    $good = 0; foreach ($b as $v) if ($v['D'] + $v['M'] + $v['L'] >= $minN) $good++;
    if ($good < 2) { $constant[] = $f; $tables[$f] = $b; continue; }          // nothing to compare: skip from ranking and rules
    $chi = 0.0; $df = 0; $p0 = $baseDirect;
    $chm = 0.0; $dfm = 0; $q0 = $baseMshare;
    $chl = 0.0; $dfl = 0; $r0 = $baseML;
    foreach ($b as $v) {
        $n = $v['D'] + $v['M'] + $v['L'];
        if ($n >= 10 && $p0 > 0 && $p0 < 1) { $chi += pow($v['D'] - $n * $p0, 2) / ($n * $p0 * (1 - $p0)); $df++; }
        $nw = $v['D'] + $v['M'];
        if ($nw >= 10 && $q0 > 0 && $q0 < 1) { $chm += pow($v['M'] - $nw * $q0, 2) / ($nw * $q0 * (1 - $q0)); $dfm++; }
        $nf = $v['M'] + $v['L'];
        if ($nf >= 10 && $r0 > 0 && $r0 < 1) { $chl += pow($v['M'] - $nf * $r0, 2) / ($nf * $r0 * (1 - $r0)); $dfl++; }
    }
    $df = max(1, $df - 1); $dfm = max(1, $dfm - 1);
    $rankD[$f] = ($chi - $df) / sqrt(2 * $df);          // ~0 = random; >= 3 = clearly not random
    $rankM[$f] = ($chm - $dfm) / sqrt(2 * $dfm);
    $dfl = max(1, $dfl - 1); $rankML[$f] = ($chl - $dfl) / sqrt(2 * $dfl);
    $tables[$f] = $b;
}
arsort($rankD);
$usable = array_keys($rankD);                            // non-constant features

// =============================================================================
// VIEW "adv" - ADVANCED STATISTICS (research-grade). Uses the trades and properties built above.
//   mtg_lab.php?view=adv&target=direct|win|second
// Everything is out-of-sample or corrected for the number of things tried:
//   design effect / power, binomial tests, structural break (permutation), runs test, trend test,
//   Benjamini-Hochberg FDR over every bucket of every property, walk-forward (expanding window by year)
//   L2 logistic regression and gradient-boosted stumps, AUC with Hanley-McNeil SE and permutation p-value,
//   calibration, decile-by-model trading simulation with day-clustered bootstrap confidence intervals.
// =============================================================================
if ($view === 'adv'):
set_time_limit(600);
mt_srand(20260711);

function adv_phi(float $z): float
{
    $t = 1.0 / (1.0 + 0.2316419 * abs($z)); $d = 0.3989423 * exp(-$z * $z / 2);
    $p = $d * $t * (0.3193815 + $t * (-0.3565638 + $t * (1.781478 + $t * (-1.821256 + $t * 1.330274))));
    return $z > 0 ? 1.0 - $p : $p;
}
function adv_p2(float $z): float { return min(1.0, 2.0 * adv_phi(-abs($z))); }
function adv_sig(float $z): float { return 1.0 / (1.0 + exp(-max(-30.0, min(30.0, $z)))); }
function adv_ranks(array $v): array
{
    $n = count($v); $ix = range(0, $n - 1);
    usort($ix, function ($a, $b) use ($v) { return $v[$a] <=> $v[$b]; });
    $r = array_fill(0, $n, 0.0); $i = 0;
    while ($i < $n) {
        $j = $i; while ($j + 1 < $n && $v[$ix[$j + 1]] == $v[$ix[$i]]) $j++;
        $avg = ($i + $j) / 2 + 1; for ($k = $i; $k <= $j; $k++) $r[$ix[$k]] = $avg; $i = $j + 1;
    }
    return $r;
}
function adv_auc_r(array $r, array $y): float
{
    $n1 = 0; $s = 0.0; foreach ($y as $i => $v) if ($v) { $n1++; $s += $r[$i]; }
    $n0 = count($y) - $n1; if ($n1 === 0 || $n0 === 0) return 0.5;
    return ($s - $n1 * ($n1 + 1) / 2) / ($n1 * $n0);
}
function adv_auc_se(float $a, int $n1, int $n0): float
{
    if ($n1 < 2 || $n0 < 2) return 1.0;
    $q1 = $a / (2 - $a); $q2 = 2 * $a * $a / (1 + $a);
    return sqrt(max(0.0, ($a * (1 - $a) + ($n1 - 1) * ($q1 - $a * $a) + ($n0 - 1) * ($q2 - $a * $a)) / ($n1 * $n0)));
}
function adv_logloss(array $p, array $y): float
{
    $s = 0.0; $n = count($y);
    foreach ($y as $i => $v) { $q = max(1e-6, min(1 - 1e-6, $p[$i])); $s -= $v ? log($q) : log(1 - $q); }
    return $n ? $s / $n : 0.0;
}
// choose the k properties most correlated with the outcome (training data only) + standardisation constants
function adv_select(array $X, array $y, int $k): array
{
    $n = count($X); $d = count($X[0]); $mean = array_fill(0, $d, 0.0); $sd = array_fill(0, $d, 0.0);
    foreach ($X as $row) for ($j = 0; $j < $d; $j++) $mean[$j] += $row[$j];
    for ($j = 0; $j < $d; $j++) $mean[$j] /= $n;
    foreach ($X as $row) for ($j = 0; $j < $d; $j++) { $e = $row[$j] - $mean[$j]; $sd[$j] += $e * $e; }
    for ($j = 0; $j < $d; $j++) $sd[$j] = max(1e-9, sqrt($sd[$j] / $n));
    $ym = array_sum($y) / $n; $ys = sqrt(max(1e-12, $ym * (1 - $ym))); $cor = array_fill(0, $d, 0.0);
    foreach ($X as $i => $row) { $e = $y[$i] - $ym; for ($j = 0; $j < $d; $j++) $cor[$j] += ($row[$j] - $mean[$j]) * $e; }
    for ($j = 0; $j < $d; $j++) $cor[$j] = abs($cor[$j] / ($n * $sd[$j] * $ys));
    arsort($cor); $idx = array_slice(array_keys($cor), 0, $k);
    return ['idx' => $idx, 'mean' => $mean, 'sd' => $sd];
}
function adv_logit_fit(array $X, array $y, array $sel, int $iters, float $lambda): array
{
    $n = count($X); $idx = $sel['idx']; $k = count($idx);
    $Z = [];
    foreach ($X as $i => $row) { $z = []; foreach ($idx as $a => $j) $z[$a] = max(-4.0, min(4.0, ($row[$j] - $sel['mean'][$j]) / $sel['sd'][$j])); $Z[$i] = $z; }
    $w = array_fill(0, $k, 0.0); $b = 0.0; $m1 = array_fill(0, $k + 1, 0.0); $m2 = array_fill(0, $k + 1, 0.0);
    $lr = 0.05; $b1 = 0.9; $b2 = 0.999;
    for ($it = 1; $it <= $iters; $it++) {
        $gw = array_fill(0, $k, 0.0); $gb = 0.0;
        foreach ($Z as $i => $z) {
            $s = $b; for ($a = 0; $a < $k; $a++) $s += $w[$a] * $z[$a];
            $e = adv_sig($s) - $y[$i]; $gb += $e; for ($a = 0; $a < $k; $a++) $gw[$a] += $e * $z[$a];
        }
        for ($a = 0; $a <= $k; $a++) {
            $g = $a < $k ? $gw[$a] / $n + $lambda * $w[$a] : $gb / $n;
            $m1[$a] = $b1 * $m1[$a] + (1 - $b1) * $g; $m2[$a] = $b2 * $m2[$a] + (1 - $b2) * $g * $g;
            $step = $lr * ($m1[$a] / (1 - pow($b1, $it))) / (sqrt($m2[$a] / (1 - pow($b2, $it))) + 1e-8);
            if ($a < $k) $w[$a] -= $step; else $b -= $step;
        }
    }
    return ['sel' => $sel, 'w' => $w, 'b' => $b];
}
function adv_logit_pred(array $m, array $x): float
{
    $s = $m['b'];
    foreach ($m['sel']['idx'] as $a => $j) $s += $m['w'][$a] * max(-4.0, min(4.0, ($x[$j] - $m['sel']['mean'][$j]) / $m['sel']['sd'][$j]));
    return adv_sig($s);
}
// gradient boosting with decision stumps (logistic loss, Newton leaf values, shrinkage)
function adv_boost_fit(array $X, array $y, array $idx, int $rounds, float $lr = 0.1, int $nb = 8): array
{
    $n = count($X); $k = count($idx); $thr = []; $B = [];
    foreach ($idx as $a => $j) {
        $col = []; foreach ($X as $i => $row) $col[$i] = $row[$j];
        $s = $col; sort($s); $t = [];
        for ($q = 1; $q < $nb; $q++) $t[] = $s[(int)floor($q * ($n - 1) / $nb)];
        $t = array_values(array_unique($t)); $thr[$a] = $t;
        foreach ($col as $i => $v) { $bn = 0; foreach ($t as $tv) if ($v > $tv) $bn++; $B[$a][$i] = $bn; }
    }
    $ym = max(0.02, min(0.98, array_sum($y) / $n)); $base = log($ym / (1 - $ym));
    $F = array_fill(0, $n, $base); $stumps = []; $gain = [];
    for ($r = 0; $r < $rounds; $r++) {
        $res = []; $hs = [];
        for ($i = 0; $i < $n; $i++) { $p = adv_sig($F[$i]); $res[$i] = $y[$i] - $p; $hs[$i] = max(1e-6, $p * (1 - $p)); }
        $SR = array_sum($res); $SH = array_sum($hs); $best = null;
        for ($a = 0; $a < $k; $a++) {
            $nbins = count($thr[$a]) + 1; if ($nbins < 2) continue;
            $sr = array_fill(0, $nbins, 0.0); $sh = array_fill(0, $nbins, 0.0); $sc = array_fill(0, $nbins, 0);
            $Ba = $B[$a];
            for ($i = 0; $i < $n; $i++) { $b = $Ba[$i]; $sr[$b] += $res[$i]; $sh[$b] += $hs[$i]; $sc[$b]++; }
            $lr_ = 0.0; $lh = 0.0; $lc = 0;
            for ($s = 0; $s < $nbins - 1; $s++) {
                $lr_ += $sr[$s]; $lh += $sh[$s]; $lc += $sc[$s];
                if ($lc < 30 || $n - $lc < 30) continue;
                $g = $lr_ * $lr_ / ($lh + 1) + ($SR - $lr_) * ($SR - $lr_) / ($SH - $lh + 1) - $SR * $SR / ($SH + 1);
                if ($best === null || $g > $best['g']) $best = ['a' => $a, 's' => $s, 'g' => $g, 'vl' => $lr_ / ($lh + 1), 'vr' => ($SR - $lr_) / ($SH - $lh + 1)];
            }
        }
        if ($best === null) break;
        $a = $best['a']; $Ba = $B[$a];
        for ($i = 0; $i < $n; $i++) $F[$i] += $lr * ($Ba[$i] <= $best['s'] ? $best['vl'] : $best['vr']);
        $j = $idx[$a]; $stumps[] = [$j, $thr[$a][$best['s']], $best['vl'], $best['vr']];
        $gain[$j] = ($gain[$j] ?? 0.0) + $best['g'];
    }
    return ['base' => $base, 'stumps' => $stumps, 'lr' => $lr, 'gain' => $gain];
}
function adv_boost_pred(array $m, array $x): float
{
    $F = $m['base']; foreach ($m['stumps'] as [$j, $t, $vl, $vr]) $F += $m['lr'] * ($x[$j] <= $t ? $vl : $vr);
    return adv_sig($F);
}
// day-clustered bootstrap of EV per bet for a set of (date => [bets, wins])
function adv_boot_ev(array $days, float $payout, int $B): array
{
    $keys = array_keys($days); $D = count($keys); if ($D < 5) return [null, null];
    $ev = [];
    for ($b = 0; $b < $B; $b++) {
        $n = 0; $w = 0;
        for ($i = 0; $i < $D; $i++) { $d = $days[$keys[mt_rand(0, $D - 1)]]; $n += $d[0]; $w += $d[1]; }
        if ($n > 0) $ev[] = ($w * $payout - ($n - $w)) / $n;
    }
    if (count($ev) < 20) return [null, null];
    sort($ev); $c = count($ev);
    return [$ev[(int)floor(0.025 * ($c - 1))], $ev[(int)ceil(0.975 * ($c - 1))]];
}

$target  = in_array($_GET['target'] ?? '', ['win', 'second'], true) ? $_GET['target'] : 'direct';
$kFeat   = max(5, min(60, (int)($_GET['kfeat'] ?? 30)));
$iters   = max(30, min(300, (int)($_GET['iters'] ?? 100)));
$rounds  = max(10, min(200, (int)($_GET['rounds'] ?? 60)));
$perms   = max(50, min(1000, (int)($_GET['perms'] ?? 300)));
$boots   = max(100, min(2000, (int)($_GET['boots'] ?? 500)));
$minTrYears = max(1, min(8, (int)($_GET['mintrain'] ?? 3)));
$qFdr    = max(0.01, min(0.5, (float)($_GET['fdr'] ?? 0.10)));
$tName = ['direct' => 'Direct win on the first trade candle', 'win' => 'any win (Direct or MTG1)', 'second' => 'MTG1 leg wins (2nd candle) given the 1st candle failed'][$target];
$hasBE = $target !== 'win';

// ---- samples ----
$afeats = array_values(array_filter($numKeys, function ($f) use ($constant) { return !in_array($f, $constant, true); }));
$samples = [];
foreach ($trades as $t) {
    if ($target === 'second' && $t['cls'] === 'D') continue;
    $y = $target === 'direct' ? ($t['cls'] === 'D' ? 1 : 0) : ($target === 'win' ? ($t['cls'] !== 'L' ? 1 : 0) : ($t['cls'] === 'M' ? 1 : 0));
    $x = []; foreach ($afeats as $f) $x[] = (float)$t['num'][$f];
    $x[] = (float)(int)substr($t['t'], 11, 2); $x[] = (float)date('N', $t['ts']);
    $samples[] = ['ts' => $t['ts'], 'date' => $t['date'], 'y' => $y, 'x' => $x, 'yr' => (int)date('Y', $t['ts']), 'pr' => $t['pair']];
}
$dnames = array_merge($afeats, ['hour', 'dow']);
$M = count($samples); $W = 0; foreach ($samples as $s) $W += $s['y'];
$p0 = $M ? $W / $M : 0.5; $be = $hasBE ? $beDirect : 0.5;

// ---- 1. design effect (intraclass correlation within trading days) ----
$cl = [];
foreach ($samples as $s) { if (!isset($cl[$s['date']])) $cl[$s['date']] = [0, 0]; $cl[$s['date']][0]++; $cl[$s['date']][1] += $s['y']; }
$K = count($cl); $ssb = 0.0; $ssw = 0.0; $sumM2 = 0.0;
foreach ($cl as $c) { $pj = $c[1] / $c[0]; $ssb += $c[0] * pow($pj - $p0, 2); $ssw += $c[1] * pow(1 - $pj, 2) + ($c[0] - $c[1]) * pow($pj, 2); $sumM2 += $c[0] * $c[0]; }
$msb = $K > 1 ? $ssb / ($K - 1) : 0; $msw = ($M - $K) > 0 ? $ssw / ($M - $K) : 0; $m0 = $K > 1 ? ($M - $sumM2 / $M) / ($K - 1) : 1;
$icc = ($msb + ($m0 - 1) * $msw) > 0 ? ($msb - $msw) / ($msb + ($m0 - 1) * $msw) : 0.0; $icc = max(-0.2, min(1.0, $icc));
$deff = max(1.0, 1 + ($M / max(1, $K) - 1) * max(0.0, $icc)); $nEff = $M / $deff;
$sdP = sqrt(max(1e-12, $p0 * (1 - $p0)));
$zBE = ($p0 - $be) / ($sdP / sqrt(max(1, $M))); $zBEadj = $zBE / sqrt($deff);
$mde = function (float $n) use ($sdP) { return (1.96 + 0.8416) * $sdP / sqrt(max(1.0, $n)); };

// ---- 2. time structure: yearly rates, trend, structural break, runs ----
$yr = [];
foreach ($samples as $s) { if (!isset($yr[$s['yr']])) $yr[$s['yr']] = [0, 0]; $yr[$s['yr']][0]++; $yr[$s['yr']][1] += $s['y']; }
ksort($yr);
$t0 = $M ? $samples[0]['ts'] : 0; $mt = 0.0; foreach ($samples as $s) $mt += ($s['ts'] - $t0) / 31557600; $mt /= max(1, $M);
$sxx = 0.0; $sxy = 0.0; foreach ($samples as $s) { $dx = ($s['ts'] - $t0) / 31557600 - $mt; $sxx += $dx * $dx; $sxy += $dx * ($s['y'] - $p0); }
$slope = $sxx > 0 ? $sxy / $sxx : 0.0; $seSl = $sxx > 0 ? $sdP / sqrt($sxx) : 1.0; $zSl = $slope / $seSl; $zSlAdj = $zSl / sqrt($deff);
// single change-point in the success rate (max likelihood-ratio), permutation p-value
$yy = array_column($samples, 'y');
$ll = function (float $s, float $n) { if ($n <= 0) return 0.0; $p = min(1 - 1e-9, max(1e-9, $s / $n)); return $s * log($p) + ($n - $s) * log(1 - $p); };
$cpStat = function (array $v) use ($ll) {
    $n = count($v); $tot = array_sum($v); $l0 = $ll($tot, $n); $c = 0; $bestL = 0.0; $bestK = 0;
    for ($i = 0; $i < $n - 1; $i++) { $c += $v[$i]; $k1 = $i + 1; if ($k1 < 50 || $n - $k1 < 50) continue; $l = $ll($c, $k1) + $ll($tot - $c, $n - $k1) - $l0; if ($l > $bestL) { $bestL = $l; $bestK = $k1; } }
    return [2 * $bestL, $bestK];
};
[$cpObs, $cpK] = $M > 200 ? $cpStat($yy) : [0, 0];
$cpExceed = 0; $perm = $yy;
for ($b = 0; $b < $perms && $M > 200; $b++) { shuffle($perm); if ($cpStat($perm)[0] >= $cpObs) $cpExceed++; }
$cpP = ($cpExceed + 1) / ($perms + 1);
$cpDate = ($cpK > 0) ? date('Y-m-d', $samples[$cpK]['ts']) : '-';
$cpBefore = $cpK ? array_sum(array_slice($yy, 0, $cpK)) / $cpK : null; $cpAfter = $cpK ? array_sum(array_slice($yy, $cpK)) / max(1, $M - $cpK) : null;
// Wald-Wolfowitz runs test on the time-ordered sequence
$runs = 1; for ($i = 1; $i < $M; $i++) if ($yy[$i] !== $yy[$i - 1]) $runs++;
$n1r = $W; $n0r = $M - $W;
$muR = $M ? 1 + 2 * $n1r * $n0r / $M : 0; $varR = $M > 1 ? 2 * $n1r * $n0r * (2 * $n1r * $n0r - $M) / ($M * $M * ($M - 1)) : 1;
$zRuns = $varR > 0 ? ($runs - $muR) / sqrt($varR) : 0;

// ---- 3. multiple testing over every bucket of every property (Benjamini-Hochberg FDR) ----
$tests = [];
foreach ($usable as $f) {
    foreach ($tables[$f] as $k => $v) {
        if ($target === 'direct') { $x = $v['D']; $n = $v['D'] + $v['M'] + $v['L']; }
        elseif ($target === 'win') { $x = $v['D'] + $v['M']; $n = $v['D'] + $v['M'] + $v['L']; }
        else { $x = $v['M']; $n = $v['M'] + $v['L']; }
        if ($n < $minN) continue;
        $z = ($x - $n * $p0) / sqrt($n * $p0 * (1 - $p0));
        $per = [];
        foreach ([0, 1] as $pi) {
            $c = $v['p'][$pi];
            if ($target === 'direct') { $xx = $c[0]; $nn = array_sum($c); } elseif ($target === 'win') { $xx = $c[0] + $c[1]; $nn = array_sum($c); } else { $xx = $c[1]; $nn = $c[1] + $c[2]; }
            $per[$pi] = $nn >= 15 ? $xx / $nn : null;
        }
        $tests[] = ['f' => $f, 'k' => $k, 'n' => $n, 'x' => $x, 'rate' => $x / $n, 'z' => $z, 'p' => adv_p2($z), 'old' => $per[0], 'new' => $per[1]];
    }
}
usort($tests, function ($a, $b) { return $a['p'] <=> $b['p']; });
$mT = count($tests); $bhK = 0;
foreach ($tests as $i => $t) if ($t['p'] <= ($i + 1) / max(1, $mT) * $qFdr) $bhK = $i + 1;
$qv = []; $minQ = 1.0;
for ($i = $mT - 1; $i >= 0; $i--) { $minQ = min($minQ, $tests[$i]['p'] * $mT / ($i + 1)); $tests[$i]['q'] = $minQ; }
$nSig05 = 0; foreach ($tests as $t) if ($t['p'] < 0.05) $nSig05++;
$bonf = 0.05 / max(1, $mT); $nBonf = 0; foreach ($tests as $t) if ($t['p'] < $bonf) $nBonf++;

// ---- 4. walk-forward machine learning (expanding window by calendar year) ----
$years = array_keys($yr); $folds = []; $oos = ['lr' => [], 'gb' => [], 'base' => []];
$impLR = []; $impGB = []; $signLR = [];
foreach ($years as $ty) {
    $trI = []; $teI = []; $trYears = [];
    foreach ($samples as $i => $s) { if ($s['yr'] < $ty) { $trI[] = $i; $trYears[$s['yr']] = 1; } elseif ($s['yr'] === $ty) $teI[] = $i; }
    if (count($trI) < 500 || count($trYears) < $minTrYears || count($teI) < 80) continue;
    $X = []; $Y = []; foreach ($trI as $i) { $X[] = $samples[$i]['x']; $Y[] = $samples[$i]['y']; }
    $sel = adv_select($X, $Y, min($kFeat, count($dnames)));
    $lr = adv_logit_fit($X, $Y, $sel, $iters, 0.02);
    $gb = adv_boost_fit($X, $Y, $sel['idx'], $rounds);
    $pb = array_sum($Y) / count($Y);
    $fp = ['lr' => [], 'gb' => []]; $fy = [];
    foreach ($teI as $i) { $x = $samples[$i]['x']; $fp['lr'][] = adv_logit_pred($lr, $x); $fp['gb'][] = adv_boost_pred($gb, $x); $fy[] = $samples[$i]['y']; }
    foreach (['lr', 'gb'] as $mk) {
        $o = $fp[$mk]; $n = count($o); $ord = $o; arsort($ord); $rk = 0; $pcts = [];
        foreach ($ord as $ii => $pv) { $rk++; $pcts[$ii] = $rk / $n; }
        foreach ($teI as $ii => $i) $oos[$mk][] = ['p' => $o[$ii], 'y' => $fy[$ii], 'date' => $samples[$i]['date'], 'pct' => $pcts[$ii], 'fold' => $ty];
    }
    foreach ($teI as $ii => $i) $oos['base'][] = ['p' => $pb, 'y' => $fy[$ii]];
    $rLr = adv_ranks($fp['lr']); $rGb = adv_ranks($fp['gb']);
    $folds[] = ['yr' => $ty, 'ntr' => count($trI), 'nte' => count($teI), 'rate' => array_sum($fy) / count($fy), 'aucLr' => adv_auc_r($rLr, $fy), 'aucGb' => adv_auc_r($rGb, $fy), 'sel' => $sel];
    foreach ($sel['idx'] as $a => $j) { $impLR[$j] = ($impLR[$j] ?? 0.0) + abs($lr['w'][$a]); $signLR[$j][] = $lr['w'][$a] > 0 ? 1 : -1; }
    $tg = array_sum($gb['gain']) ?: 1.0; foreach ($gb['gain'] as $j => $g) $impGB[$j] = ($impGB[$j] ?? 0.0) + $g / $tg;
}
$mlOk = count($folds) >= 2;
$mdl = [];
if ($mlOk) {
    $yo = array_column($oos['lr'], 'y'); $n1 = array_sum($yo); $n0 = count($yo) - $n1; $nb = count($yo);
    $llBase = adv_logloss(array_column($oos['base'], 'p'), $yo);
    foreach (['lr' => 'Regularised logistic regression', 'gb' => 'Boosted decision stumps'] as $mk => $nm) {
        $pp = array_column($oos[$mk], 'p'); $rk = adv_ranks($pp); $auc = adv_auc_r($rk, $yo); $se = adv_auc_se($auc, (int)$n1, (int)$n0);
        $exceed = 0; $pe = $yo; for ($b = 0; $b < $perms; $b++) { shuffle($pe); if (adv_auc_r($rk, $pe) >= $auc) $exceed++; }
        $lg = adv_logloss($pp, $yo); $br = 0.0; foreach ($yo as $i => $v) $br += pow($pp[$i] - $v, 2); $br /= $nb;
        $brB = 0.0; foreach ($yo as $i => $v) $brB += pow($oos['base'][$i]['p'] - $v, 2); $brB /= $nb;
        // calibration deciles
        $ord = $pp; asort($ord); $keys = array_keys($ord); $cal = [];
        for ($d = 0; $d < 10; $d++) {
            $a = (int)floor($d * $nb / 10); $b2 = (int)floor(($d + 1) * $nb / 10); $sp = 0.0; $sy = 0; $c = 0;
            for ($i = $a; $i < $b2; $i++) { $sp += $pp[$keys[$i]]; $sy += $yo[$keys[$i]]; $c++; }
            $cal[] = ['n' => $c, 'pred' => $c ? $sp / $c : 0, 'act' => $c ? $sy / $c : 0, 'w' => $sy];
        }
        // trading simulation: top q% by within-fold rank
        $sim = [];
        foreach ([0.05, 0.10, 0.20, 0.30, 0.50, 1.00] as $q) {
            $days = []; $n = 0; $w = 0;
            foreach ($oos[$mk] as $o) { if ($o['pct'] > $q + 1e-9) continue; $n++; $w += $o['y']; if (!isset($days[$o['date']])) $days[$o['date']] = [0, 0]; $days[$o['date']][0]++; $days[$o['date']][1] += $o['y']; }
            [$lo, $hi] = $hasBE ? adv_boot_ev($days, $payout, $boots) : [null, null];
            $sim[] = ['q' => $q, 'n' => $n, 'w' => $w, 'ev' => $n ? ($w * $payout - ($n - $w)) / $n : 0, 'lo' => $lo, 'hi' => $hi];
        }
        $mdl[$mk] = ['name' => $nm, 'auc' => $auc, 'se' => $se, 'p' => ($exceed + 1) / ($perms + 1), 'logloss' => $lg, 'brier' => $br, 'brierBase' => $brB, 'cal' => $cal, 'sim' => $sim];
    }
}
arsort($impLR); arsort($impGB);
// ---- auto verdict ----
$verdict = [];
$verdict[] = ($hasBE ? 'Overall the target succeeds ' . $pct($p0) . ' of the time versus a break-even of ' . $pct($be) . ' (z = ' . number_format($zBE, 1) . ', ' . number_format($zBEadj, 1) . ' after correcting for same-day clustering).' : 'Overall the target succeeds ' . $pct($p0) . ' of the time.');
$verdict[] = $bhK > 0 ? $bhK . ' of ' . $mT . ' property buckets survive false-discovery control at q = ' . $qFdr . '.' : 'None of the ' . $mT . ' property buckets survives false-discovery control at q = ' . $qFdr . ' (about ' . round(0.05 * $mT) . ' would look "significant" at p < 0.05 by luck alone; ' . $nSig05 . ' did).';
if ($mlOk) {
    $best = null; foreach ($mdl as $mk => $m) if ($best === null || $m['auc'] > $mdl[$best]['auc']) $best = $mk;
    $b = $mdl[$best];
    $verdict[] = 'Best walk-forward model (' . $b['name'] . '): out-of-sample AUC ' . number_format($b['auc'], 3) . ' (95% range ' . number_format($b['auc'] - 1.96 * $b['se'], 3) . ' - ' . number_format($b['auc'] + 1.96 * $b['se'], 3) . ', permutation p = ' . number_format($b['p'], 3) . '). 0.500 = no predictive power.';
    $anyProfit = false; foreach ($mdl as $m) foreach ($m['sim'] as $sm) if ($sm['q'] < 1 && $sm['lo'] !== null && $sm['lo'] > 0 && $sm['n'] >= 100) $anyProfit = true;
    $verdict[] = $anyProfit ? 'At least one top-ranked slice has a bootstrap EV interval entirely above zero - see section 5 and re-check with more data.' : 'No top-ranked slice of the model has an EV confidence interval entirely above zero: nothing here is a demonstrated profitable edge.';
}
?><!doctype html>
<html><head><meta charset="utf-8"><title>Upgrade V2 Advanced Statistics</title>
<style>
body{font:14px Arial;margin:24px;background:#fafafa;color:#222;max-width:1250px}
h2{margin:0 0 4px} h3{margin:32px 0 8px} h4{margin:18px 0 6px} .sub{color:#666;margin-bottom:12px;line-height:1.45}
form{background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 14px;margin-bottom:14px}
form label{margin-right:14px;font-size:13px;display:inline-block;margin-bottom:4px} input,select{padding:5px;margin-left:4px} button{padding:6px 14px}
.card{display:inline-block;background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 16px;margin:0 10px 10px 0;min-width:150px;vertical-align:top}
.card b{display:block;font-size:22px} .card small{color:#666}
table{border-collapse:collapse;background:#fff;margin-bottom:6px} th,td{border:1px solid #ddd;padding:5px 9px;font-size:13px;text-align:right}
th{background:#222;color:#fff} td.k,th.k{text-align:left}
.good{background:#e6f6e6;color:#1b7f3b;font-weight:bold}.bad{background:#fde8e8;color:#b00020;font-weight:bold}.mid{color:#b26a00}.na{color:#999}.muted{color:#777;font-size:12px;font-weight:normal}
.note{background:#fff3cd;border:1px solid #e6d28a;padding:8px 10px;margin:10px 0;font-size:13px;line-height:1.45}
.verdict{background:#eef3fb;border:1px solid #c9d7ee;padding:10px 14px;margin:10px 0;font-size:14px;line-height:1.55}
code{background:#eee;padding:1px 4px;border-radius:3px}
</style></head><body>
<div class="sub" style="margin-bottom:6px">View: <a href="?">Candle &amp; rule lab</a> | <a href="?view=explore">Pattern explorer</a> | <b>Advanced statistics</b> | <a href="?view=scan&amp;budget=40">Entry-path scanner</a></div>
<h2>Advanced statistics - is there any signal that survives honest testing?</h2>
<div class="sub">Research-grade checks: every number below is either out-of-sample (walk-forward by year), corrected for how many things were tried (false-discovery rate), or corrected for trades on the same day being correlated (cluster bootstrap / design effect). Target: <b><?= $h($tName) ?></b>. Properties used: <?= count($dnames) ?><?= $useCtx ? ' (including entry-path data and indicators)' : ' (run the entry-path scanner to add indicators / streak / consolidation data)' ?>.</div>
<form method="get">
  <input type="hidden" name="view" value="adv">
  <label>Target <select name="target"><option value="direct"<?= $target === 'direct' ? ' selected' : '' ?>>Direct win (1st candle)</option><option value="win"<?= $target === 'win' ? ' selected' : '' ?>>any win (Direct or MTG1)</option><option value="second"<?= $target === 'second' ? ' selected' : '' ?>>MTG1 leg wins after 1st failed</option></select></label>
  <label>Payout <input name="payout" size="4" value="<?= $h($payout) ?>"></label>
  <label>Min trades per bucket <input name="min_n" size="4" value="<?= $h($minN) ?>"></label>
  <label>FDR q <input name="fdr" size="4" value="<?= $h($qFdr) ?>"></label>
  <label>Model inputs <input name="kfeat" size="3" value="<?= $h($kFeat) ?>"></label>
  <label>Boost rounds <input name="rounds" size="3" value="<?= $h($rounds) ?>"></label>
  <label>Logit iterations <input name="iters" size="3" value="<?= $h($iters) ?>"></label>
  <label>Permutations <input name="perms" size="4" value="<?= $h($perms) ?>"></label>
  <label>Bootstraps <input name="boots" size="4" value="<?= $h($boots) ?>"></label>
  <label>Min training years <input name="mintrain" size="2" value="<?= $h($minTrYears) ?>"></label>
  <button>Run</button>
</form>
<div class="verdict"><b>Summary (auto-generated)</b><ul style="margin:6px 0 0 18px;padding:0"><?php foreach ($verdict as $v): ?><li><?= $h($v) ?></li><?php endforeach; ?></ul></div>
<?php if ($err): ?><div class="note">SQL error: <?= $h($err) ?></div><?php endif; ?>

<h3>1. Design: how much evidence can this data ever give?</h3>
<div>
  <div class="card">observations<b><?= $h($M) ?></b><small><?= $h($K) ?> trading days</small></div>
  <div class="card">success rate<b><?= $pct($p0) ?></b><small><?= $hasBE ? 'break-even ' . $pct($be) : 'any-win rate' ?></small></div>
  <div class="card">same-day correlation (ICC)<b><?= number_format($icc, 3) ?></b><small>design effect <?= number_format($deff, 2) ?></small></div>
  <div class="card">effective sample size<b><?= number_format($nEff, 0) ?></b><small>after clustering</small></div>
</div>
<div class="sub">Trades on the same day move together (same news, same market), so <?= $h($M) ?> trades carry the information of about <?= number_format($nEff, 0) ?> independent ones. <b>Power:</b> the smallest real difference from <?= $pct($p0) ?> that a test on <i>n</i> trades would detect with 80% power:</div>
<table><tr><th>trades in the bucket</th><?php foreach ([100, 200, 500, 1000, 2000, 4000] as $nn): ?><th><?= $nn ?></th><?php endforeach; ?></tr>
<tr><td class="k">smallest detectable edge (percentage points)</td><?php foreach ([100, 200, 500, 1000, 2000, 4000] as $nn): ?><td><?= number_format(100 * $mde($nn / $deff), 1) ?></td><?php endforeach; ?></tr></table>
<?php if ($hasBE): ?><div class="note">To turn <?= $pct($p0) ?> into the <?= $pct($be) ?> break-even you need an edge of <?= number_format(100 * ($be - $p0), 1) ?> points. A filter keeping only a few hundred trades cannot prove an edge that small: it needs about <?= number_format(pow((1.96 + 0.8416) * $sdP / max(0.001, $be - $p0), 2) * $deff, 0) ?> trades in the filtered set (including clustering). That is why individual "pockets" of 100-300 trades keep failing on new data.</div><?php endif; ?>

<h3>2. Is the process stable, independent and free of a trend?</h3>
<table><tr><th class="k">test</th><th>statistic</th><th>p-value</th><th class="k">reading</th></tr>
<?php if ($hasBE): ?><tr><td class="k">Rate vs break-even (binomial z, clustering-adjusted)</td><td><?= number_format($zBEadj, 2) ?></td><td><?= number_format(adv_p2($zBEadj), 4) ?></td><td class="k <?= $zBEadj < -1.96 ? 'bad' : ($zBEadj > 1.96 ? 'good' : 'mid') ?>"><?= $zBEadj < -1.96 ? 'rate is significantly BELOW break-even' : ($zBEadj > 1.96 ? 'rate is significantly above break-even' : 'cannot be told apart from break-even') ?></td></tr><?php endif; ?>
<tr><td class="k">Linear trend of the rate over time (per year)</td><td><?= number_format(100 * $slope, 2) ?> pp/yr (z <?= number_format($zSlAdj, 2) ?>)</td><td><?= number_format(adv_p2($zSlAdj), 4) ?></td><td class="k <?= abs($zSlAdj) > 1.96 ? ($slope < 0 ? 'bad' : 'good') : 'na' ?>"><?= abs($zSlAdj) > 1.96 ? ($slope < 0 ? 'the rate is DECAYING over time' : 'the rate is improving over time') : 'no significant drift' ?></td></tr>
<tr><td class="k">Structural break (best single change-point, permutation)</td><td>LR <?= number_format($cpObs, 1) ?> at <?= $h($cpDate) ?>: <?= $pct($cpBefore) ?> before, <?= $pct($cpAfter) ?> after</td><td><?= number_format($cpP, 3) ?></td><td class="k <?= $cpP < 0.05 ? 'mid' : 'na' ?>"><?= $cpP < 0.05 ? 'the success rate genuinely changed level around this date' : 'no evidence of a level shift' ?></td></tr>
<tr><td class="k">Runs test (are results in time order independent?)</td><td>z <?= number_format($zRuns, 2) ?> (<?= $runs ?> runs vs <?= number_format($muR, 0) ?> expected)</td><td><?= number_format(adv_p2($zRuns), 4) ?></td><td class="k <?= abs($zRuns) > 1.96 ? 'mid' : 'na' ?>"><?= abs($zRuns) > 1.96 ? ($zRuns < 0 ? 'wins/losses come in streaks (positive dependence)' : 'results alternate more than chance (negative dependence)') : 'consistent with independent results' ?></td></tr></table>
<table><tr><th>year</th><th>trades</th><th>success %</th><th>95% range</th><?= $hasBE ? '<th class="k">vs break-even</th>' : '' ?></tr>
<?php foreach ($yr as $y => $c): [$lo, $hi] = wilson($c[1], $c[0]); ?>
<tr><td><?= $h($y) ?></td><td><?= $c[0] ?></td><td><b><?= $pct($c[1] / $c[0]) ?></b></td><td><?= $pct($lo) ?> - <?= $pct($hi) ?></td><?php if ($hasBE): ?><td class="k <?= $lo > $be ? 'good' : ($hi < $be ? 'bad' : 'mid') ?>"><?= $lo > $be ? 'above' : ($hi < $be ? 'below' : 'inconclusive') ?></td><?php endif; ?></tr>
<?php endforeach; ?></table>

<h3>3. Multiple testing: how many "discoveries" are real?</h3>
<div class="sub">All <?= $h($mT) ?> buckets of all properties (at least <?= $h($minN) ?> trades each) are tested against the overall rate. With so many tests, luck alone produces some "significant" results. The <b>Benjamini-Hochberg</b> procedure controls the share of false discoveries among the findings; <b>Bonferroni</b> is stricter (no false finding at all, 5% risk).</div>
<div>
  <div class="card">buckets tested<b><?= $h($mT) ?></b><small>expected by luck at p&lt;0.05: <?= round(0.05 * $mT) ?></small></div>
  <div class="card">p &lt; 0.05 (uncorrected)<b><?= $h($nSig05) ?></b><small>looks like findings</small></div>
  <div class="card">survive FDR q=<?= $h($qFdr) ?><b class="<?= $bhK > 0 ? 'good' : 'bad' ?>"><?= $h($bhK) ?></b><small>trustworthy discoveries</small></div>
  <div class="card">survive Bonferroni<b class="<?= $nBonf > 0 ? 'good' : 'bad' ?>"><?= $h($nBonf) ?></b><small>p &lt; <?= number_format($bonf, 5) ?></small></div>
</div>
<table><tr><th class="k">property</th><th class="k">bucket</th><th>trades</th><th>rate</th><th>z</th><th>p</th><th>q (FDR)</th><th>old period</th><th>new period</th><th class="k">status</th></tr>
<?php foreach (array_slice($tests, 0, 25) as $i => $t): $same = $t['old'] !== null && $t['new'] !== null && (($t['old'] > $p0) === ($t['new'] > $p0)); ?>
<tr><td class="k"><?= $h($featMeta[$t['f']][0]) ?></td><td class="k"><?= $h($t['k']) ?></td><td><?= $t['n'] ?></td><td><b><?= $pct($t['rate']) ?></b></td><td><?= number_format($t['z'], 2) ?></td><td><?= number_format($t['p'], 5) ?></td><td><?= number_format($t['q'], 3) ?></td><td><?= $pct($t['old']) ?></td><td><?= $pct($t['new']) ?></td>
    <td class="k <?= $t['q'] <= $qFdr ? ($same ? 'good' : 'mid') : 'na' ?>"><?= $t['q'] <= $qFdr ? ($same ? 'survives FDR, same sign in both periods' : 'survives FDR, sign flips between periods') : 'does not survive correction' ?></td></tr>
<?php endforeach; ?></table>

<h3>4. Walk-forward prediction: can a model learn it and still win on unseen years?</h3>
<?php if (!$mlOk): ?><div class="note">Not enough years of data for walk-forward testing yet (need at least <?= $h($minTrYears) ?> training years and 80+ trades in the test year).</div>
<?php else: ?>
<div class="sub">For every test year Y the models are trained <b>only on years before Y</b> (feature selection included) and predict year Y; all test years are pooled. Two models: L2-regularised logistic regression and gradient-boosted decision stumps (captures thresholds and non-linearities). <b>AUC</b> = probability that a randomly chosen success gets a higher score than a randomly chosen failure: 0.50 means no skill, 0.55 weak, 0.60+ useful. The p-value comes from <?= $h($perms) ?> label permutations.</div>
<table><tr><th>test year</th><th>train trades</th><th>test trades</th><th>success % in year</th><th>AUC logistic</th><th>AUC boosted</th></tr>
<?php foreach ($folds as $f): ?><tr><td><?= $h($f['yr']) ?></td><td><?= $f['ntr'] ?></td><td><?= $f['nte'] ?></td><td><?= $pct($f['rate']) ?></td><td><?= number_format($f['aucLr'], 3) ?></td><td><?= number_format($f['aucGb'], 3) ?></td></tr><?php endforeach; ?></table>
<table><tr><th class="k">model (pooled out-of-sample)</th><th>AUC</th><th>95% range</th><th>permutation p</th><th>log-loss vs baseline</th><th>Brier vs baseline</th><th class="k">verdict</th></tr>
<?php foreach ($mdl as $mk => $m): $lo = $m['auc'] - 1.96 * $m['se']; ?>
<tr><td class="k"><?= $h($m['name']) ?></td><td><b><?= number_format($m['auc'], 3) ?></b></td><td><?= number_format($lo, 3) ?> - <?= number_format($m['auc'] + 1.96 * $m['se'], 3) ?></td><td><?= number_format($m['p'], 3) ?></td>
<td><?= number_format($m['logloss'], 4) ?> vs <?= number_format($llBase, 4) ?></td><td><?= number_format($m['brier'], 4) ?> vs <?= number_format($m['brierBase'], 4) ?></td>
<td class="k <?= ($m['p'] < 0.05 && $lo > 0.5) ? 'good' : 'na' ?>"><?= ($m['p'] < 0.05 && $lo > 0.5) ? ($m['auc'] >= 0.55 ? 'real predictive skill' : 'statistically real but very weak skill') : 'no detectable skill' ?></td></tr>
<?php endforeach; ?></table>
<?php foreach ($mdl as $mk => $m): ?>
<h4>Calibration - <?= $h($m['name']) ?> (10 groups, lowest to highest predicted)</h4>
<table><tr><th>group</th><th>trades</th><th>model said</th><th>actual</th><th>95% range</th></tr>
<?php foreach ($m['cal'] as $i => $c): [$lo, $hi] = wilson($c['w'], $c['n']); ?><tr><td><?= $i + 1 ?></td><td><?= $c['n'] ?></td><td><?= $pct($c['pred']) ?></td><td><b><?= $pct($c['act']) ?></b></td><td><?= $pct($lo) ?> - <?= $pct($hi) ?></td></tr><?php endforeach; ?></table>
<?php endforeach; ?>
<div class="sub">A useful model shows <b>actual</b> rising from group 1 to group 10 and matching <b>model said</b>. A flat "actual" column means the model's confidence is noise.</div>
<h4>What the models relied on</h4>
<table><tr><th class="k">logistic: property</th><th>weight (summed over folds)</th><th>folds selected</th><th>same sign in all folds?</th><th class="k">boosted: property</th><th>share of total gain</th></tr>
<?php $ia = array_slice(array_keys($impLR), 0, 12, true); $ib = array_slice(array_keys($impGB), 0, 12, true); for ($r = 0; $r < 12; $r++): $ja = $ia[$r] ?? null; $jb = $ib[$r] ?? null; ?>
<tr><td class="k"><?= $ja !== null ? $h(($featMeta[$dnames[$ja]][0] ?? $dnames[$ja])) : '' ?></td><td><?= $ja !== null ? number_format($impLR[$ja], 2) : '' ?></td><td><?= $ja !== null ? count($signLR[$ja]) : '' ?></td><td><?= $ja !== null ? (count(array_unique($signLR[$ja])) === 1 ? 'yes' : 'no') : '' ?></td>
<td class="k"><?= $jb !== null ? $h(($featMeta[$dnames[$jb]][0] ?? $dnames[$jb])) : '' ?></td><td><?= $jb !== null ? number_format(100 * $impGB[$jb] / count($folds), 1) . '%' : '' ?></td></tr>
<?php endfor; ?></table>
<?php endif; ?>

<h3>5. Honest trading simulation (out-of-sample, cluster bootstrap)</h3>
<?php if (!$mlOk): ?><div class="note">Needs the walk-forward results above.</div><?php else: ?>
<div class="sub">Take only the trades the model ranks in the top q% <b>within their own test year</b>, bet one stake each (payout <?= $h($payout) ?>). The 95% interval comes from resampling whole trading days <?= $h($boots) ?> times, so it respects that same-day trades are correlated. A row is only evidence of an edge if the <b>whole</b> interval is above zero.</div>
<?php foreach ($mdl as $mk => $m): ?>
<h4><?= $h($m['name']) ?></h4>
<table><tr><th>top share of trades</th><th>bets</th><th>wins</th><th>win %</th><th>EV per bet</th><?= $hasBE ? '<th>95% interval of EV</th><th class="k">verdict</th>' : '' ?></tr>
<?php foreach ($m['sim'] as $sm): ?><tr><td><?= $sm['q'] < 1 ? 'top ' . round(100 * $sm['q']) . '%' : 'all (reference)' ?></td><td><?= $sm['n'] ?></td><td><?= $sm['w'] ?></td><td><b><?= $pct($sm['n'] ? $sm['w'] / $sm['n'] : null) ?></b></td>
<td class="<?= $sm['ev'] >= 0 ? 'good' : 'bad' ?>"><?= number_format($sm['ev'], 3) ?></td>
<?php if ($hasBE): ?><td><?= $sm['lo'] === null ? '-' : number_format($sm['lo'], 3) . ' to ' . number_format($sm['hi'], 3) ?></td><td class="k <?= $sm['lo'] === null ? 'na' : ($sm['lo'] > 0 ? 'good' : ($sm['hi'] < 0 ? 'bad' : 'mid')) ?>"><?= $sm['lo'] === null ? '-' : ($sm['lo'] > 0 ? 'proven edge' : ($sm['hi'] < 0 ? 'proven loss' : 'inconclusive')) ?></td><?php endif; ?></tr>
<?php endforeach; ?></table>
<?php endforeach; ?>
<?php endif; ?>

<h3>How to read this page</h3>
<div class="note">
<b>Edge claimed</b> = survives <u>all</u> of: (1) FDR control over every bucket (section 3), (2) positive out-of-sample AUC with permutation p &lt; 0.05 (section 4), (3) an EV confidence interval above zero from the day-cluster bootstrap (section 5), (4) stability over time (section 2, no structural break to a worse level).<br>
If all four fail, the most likely explanation is the simplest one: after the 3-candle streak the next candle is close to a fair coin, the payout makes a coin flip a loser, and the apparent patterns are what random data looks like when you search 100+ properties.<br>
Re-run after every backfill / scan chunk: a real signal gets stronger with more data; chance findings fade. Run the three targets (Direct, any win, MTG1 leg) - the <i>MTG1 leg</i> target tells you whether anything predicts when the second candle will rescue a failed first one.
</div>
</body></html>
<?php exit; endif;


// ---- profile: Direct vs MTG1 vs Loss trades (numeric properties) ----
$prof = [];
foreach ($numKeys as $f) {
    if (in_array($f, $constant, true)) continue;
    $v = ['D' => [], 'M' => [], 'L' => []];
    foreach ($trades as $t) $v[$t['cls']][] = $t['num'][$f];
    $st = [];
    foreach ($v as $k => $a) {
        $n = count($a); if (!$n) { $st[$k] = ['n' => 0, 'mean' => 0, 'var' => 0, 'med' => 0]; continue; }
        $mean = array_sum($a) / $n; $var = 0.0; foreach ($a as $y) $var += ($y - $mean) * ($y - $mean);
        $var = $n > 1 ? $var / ($n - 1) : 0; sort($a);
        $st[$k] = ['n' => $n, 'mean' => $mean, 'var' => $var, 'med' => $a[(int)($n / 2)]];
    }
    $tt = function ($a, $b) {
        if ($a['n'] < 2 || $b['n'] < 2) return 0.0;
        $se = sqrt($a['var'] / $a['n'] + $b['var'] / $b['n']);
        return $se > 0 ? ($a['mean'] - $b['mean']) / $se : 0.0;
    };
    $prof[$f] = ['D' => $st['D'], 'M' => $st['M'], 'L' => $st['L'], 'tDM' => $tt($st['D'], $st['M']), 'tDL' => $tt($st['D'], $st['L'])];
}
uasort($prof, function ($a, $b) { return abs($b['tDM']) <=> abs($a['tDM']); });
$pm = function ($v) { return abs($v) >= 100 ? number_format($v, 0) : number_format($v, 3); };

// ---- Part A: manual rule tester ----
$ruleTxt = trim((string)($_GET['rule'] ?? ''));
$ruleMode = (($_GET['mode'] ?? 'keep') === 'skip') ? 'skip' : 'keep';
$ruleErrs = []; $conds = [];
$getVal = function (array $t, string $n) {
    switch ($n) {
        case 'hour': return (int)substr($t['t'], 11, 2);
        case 'dow':  return (int)date('N', $t['ts']);
        case 'pull': return $t['pull'];
        case 'span': return $t['span'];
        case 'pair': return strtoupper($t['pair']);
        case 'quote': return strtoupper(substr($t['pair'], 3, 3));
        case 'base': return strtoupper(substr($t['pair'], 0, 3));
        case 'case': return strtolower($t['case']);
        case 'dir':  return strtoupper($t['dir']);
        default:     return $t['num'][$n] ?? null;
    }
};
$strNames = ['pair', 'case', 'dir', 'quote', 'base'];
if ($ruleTxt !== '') {
    $known = array_merge($numKeys, ['hour', 'dow', 'pull', 'span', 'pair', 'case', 'dir', 'quote', 'base']);
    foreach (preg_split('/[;\r\n]+/', $ruleTxt) as $part) {
        $part = trim($part); if ($part === '') continue;
        if (!preg_match('/^([a-z0-9_]+)\s*(<=|>=|!=|=|<|>|\s+not\s+in\s+|\s+in\s+)\s*(.+)$/i', $part, $m)) { $ruleErrs[] = 'cannot read: ' . $part; continue; }
        $name = strtolower($m[1]); $op = strtolower(trim(preg_replace('/\s+/', ' ', $m[2]))); $val = trim($m[3]);
        if (!in_array($name, $known, true)) { $ruleErrs[] = 'unknown property: ' . $name; continue; }
        $isStr = in_array($name, $strNames, true);
        $list = array_map('trim', explode(',', $val));
        if ($isStr) $list = array_map($name === 'case' ? 'strtolower' : 'strtoupper', $list);
        else {
            foreach ($list as $y) if (!is_numeric($y)) { $ruleErrs[] = 'not a number: ' . $y . ' in ' . $part; continue 2; }
            $list = array_map('floatval', $list);
        }
        if (in_array($op, ['<', '<=', '>', '>='], true) && $isStr) { $ruleErrs[] = $name . ' is text - use =, != or in'; continue; }
        $conds[] = ['n' => $name, 'op' => $op, 'v' => $list, 'txt' => $part];
    }
}
$condMatch = function (array $t) use ($conds, $getVal) {
    foreach ($conds as $c) {
        $v = $getVal($t, $c['n']); if ($v === null) return false;
        $a = $c['v'][0];
        switch ($c['op']) {
            case '<':  $ok = $v < $a; break;
            case '<=': $ok = $v <= $a; break;
            case '>':  $ok = $v > $a; break;
            case '>=': $ok = $v >= $a; break;
            case '=':  $ok = is_string($v) ? in_array($v, $c['v'], true) : abs($v - $a) < 1e-9; break;
            case '!=': $ok = is_string($v) ? !in_array($v, $c['v'], true) : abs($v - $a) >= 1e-9; break;
            case 'in': $ok = false; foreach ($c['v'] as $y) { if (is_string($v) ? $v === $y : abs($v - $y) < 1e-9) { $ok = true; break; } } break;
            case 'not in': $ok = true; foreach ($c['v'] as $y) { if (is_string($v) ? $v === $y : abs($v - $y) < 1e-9) { $ok = false; break; } } break;
            default: $ok = false;
        }
        if (!$ok) return false;
    }
    return true;
};
$manual = null;
if ($conds && !$ruleErrs) {
    $manual = ['sets' => []]; $years = [];
    $take = function (array $t) use ($condMatch, $ruleMode) { $m = $condMatch($t); return $ruleMode === 'keep' ? $m : !$m; };
    foreach (['Train (before ' . $split . ')' => $train, 'TEST (from ' . $split . ')' => $test, 'All history' => $trades] as $lbl => $set) {
        $tk = []; $sk = [];
        foreach ($set as $t) { if ($take($t)) $tk[] = $t; else $sk[] = $t; }
        $manual['sets'][$lbl] = ['all' => $summ($set), 'take' => $summ($tk), 'skip' => $summ($sk)];
    }
    foreach ($trades as $t) {
        $y = date('Y', $t['ts']); if (!isset($years[$y])) $years[$y] = [[0, 0, 0], [0, 0, 0]];
        $years[$y][0][$t['ci']]++; if ($take($t)) $years[$y][1][$t['ci']]++;
    }
    ksort($years); $manual['years'] = $years;
}

// ---- Part 3: learn "do not trade" rules (single + two-property) on the old data, test them on the new data ----
$uf = []; foreach ($usable as $f) $uf[] = $fid[$f];
sort($uf);
$comboF = [];                                                 // two-property rules use only the 40 strongest properties (speed, fewer lucky hits)
foreach ($usable as $f) { if (in_array($f, ['pair', 'case', 'base', 'quote'], true)) continue; $comboF[] = $fid[$f]; if (count($comboF) >= 40) break; }
sort($comboF);
$ruleName = function (array $conds) use ($feats, $featMeta, $labels) {
    $p = [];
    foreach ($conds as [$fi, $ix]) $p[] = $featMeta[$feats[$fi]][0] . ' = ' . $labels[$feats[$fi]][$ix];
    return implode('  AND  ', $p);
};
$hit = function (array $t, array $conds) { foreach ($conds as [$fi, $ix]) if ($t['bi'][$fi] !== $ix) return false; return true; };

$rules = []; $kept = $train; $trainN = count($train);
for ($step = 0; $step < $maxRules && $trainN > 0; $step++) {
    $cnt = [];
    foreach ($kept as $t) {
        $bi = $t['bi']; $ci = $t['ci'];
        foreach ($uf as $fa) {
            $ca = $fa * 128 + $bi[$fa];
            if (!isset($cnt[$ca])) $cnt[$ca] = [0, 0, 0];
            $cnt[$ca][$ci]++;
        }
        if ($combos) {
            $nc = count($comboF);
            for ($a = 0; $a < $nc - 1; $a++) {
                $fa = $comboF[$a]; $ca = ($fa * 128 + $bi[$fa] + 1) * 16384;
                for ($b = $a + 1; $b < $nc; $b++) {
                    $fb = $comboF[$b]; $k = $ca + $fb * 128 + $bi[$fb];
                    if (!isset($cnt[$k])) $cnt[$k] = [0, 0, 0];
                    $cnt[$k][$ci]++;
                }
            }
        }
    }
    $best = null; $keptN = count($kept);
    foreach ($cnt as $k => $v) {
        $n = $v[0] + $v[1] + $v[2];
        if ($n < $minN || $keptN - $n < 0.4 * $trainN) continue;      // too thin, or would remove (almost) every trade
        [, $hi] = wilson($v[0], $n);
        if ($hi >= $beDirect) continue;                                // only drop buckets that are PROVABLY losing as direct bets
        $gain = ($v[1] + $v[2]) - $v[0] * $payout;                     // stakes saved on the train data by not trading them
        if ($gain > 0 && ($best === null || $gain > $best['gain'])) $best = ['k' => $k, 'gain' => $gain];
    }
    if ($best === null) break;
    $k = $best['k'];
    if ($k >= 16384) { $A = intdiv($k, 16384) - 1; $B = $k % 16384; $cd = [[intdiv($A, 128), $A % 128], [intdiv($B, 128), $B % 128]]; }
    else            { $cd = [[intdiv($k, 128), $k % 128]]; }
    $before = count($kept);
    $kept = array_values(array_filter($kept, function ($t) use ($hit, $cd) { return !$hit($t, $cd); }));
    $rules[] = ['c' => $cd, 'gain' => $best['gain'], 'train_drop' => $before - count($kept)];
}
$testKept = $test;
foreach ($rules as $i => $rl) {
    $drop = array_values(array_filter($test, function ($t) use ($hit, $rl) { return $hit($t, $rl['c']); }));
    $rules[$i]['test'] = $summ($drop);
    $testKept = array_values(array_filter($testKept, function ($t) use ($hit, $rl) { return !$hit($t, $rl['c']); }));
}
$S = ['trainAll' => $summ($train), 'trainKept' => $summ($kept), 'testAll' => $summ($test), 'testKept' => $summ($testKept)];

// ---- wait-one-candle entry policies (needs the scanner's outcome flags nx1..nx8) ----
// If a rule is typed in the rule tester (part A), the policies are computed ONLY on the trades that rule takes,
// e.g. rule  touch50=0  (mode: trade ONLY)  = what happens when you wait after a setup whose 50% level was not touched.
$policyFilter = ($conds && !$ruleErrs) ? $take : null;
$policies = [];
if ($useCtx && $hasNx) {
    $defs = [
        ['A', 'Bet candle 1 (your normal Direct entry)',                                   [], 1],
        ['B', 'WAIT: skip candle 1, always bet candle 2',                                  [], 2],
        ['C', 'WAIT: bet candle 2 only if candle 1 FAILED (the MTG1 leg on its own)',      [1 => 0], 2],
        ['D', 'WAIT: bet candle 2 only if candle 1 WON (market already turned)',           [1 => 1], 2],
        ['E', 'WAIT: skip candles 1-2, bet candle 3 only if both FAILED',                  [1 => 0, 2 => 0], 3],
        ['F', 'WAIT: bet candle 3 only if candle 1 failed and candle 2 WON',               [1 => 0, 2 => 1], 3],
        ['G', 'WAIT: skip candles 1-3, bet candle 4 only if all three FAILED',             [1 => 0, 2 => 0, 3 => 0], 4],
        ['H', 'WAIT: bet candle 5 only if candles 1-4 ALL failed (streak still running)',  [1 => 0, 2 => 0, 3 => 0, 4 => 0], 5],
        ['I', 'WAIT: bet candle 6 only if candles 1-5 ALL failed',                         [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0], 6],
        ['J', 'WAIT: bet candle 7 only if candles 1-6 ALL failed',                         [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0], 7],
        ['K', 'WAIT: bet candle 8 only if candles 1-7 ALL failed',                         [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0, 7 => 0], 8],
    ];
    foreach ($defs as [$id, $name, $need, $bet]) {
        $c = [0, 0, 0, 0]; $pp = [[0, 0], [0, 0]];
        foreach ($trades as $t) {
            if ($policyFilter && !$policyFilter($t)) continue;
            $nx = $t['nx']; if (($nx[$bet] ?? -1) < 0) continue;
            $okc = true; foreach ($need as $kk => $vv) if (($nx[$kk] ?? -1) !== $vv) { $okc = false; break; }
            if (!$okc) continue;
            $w = $nx[$bet] === 1 ? 1 : 0; $per = $t['ts'] < $splitTs ? 0 : 1;
            $c[0] += $w; $c[1]++; $pp[$per][0] += $w; $pp[$per][1]++;
        }
        $policies[] = ['id' => $id, 'name' => $name, 'w' => $c[0], 'n' => $c[1], 'pp' => $pp];
    }
}
// ---- 5a. MTG1 wins and losses: what did the candles AFTER the result do? + martingale ladder (MTG2, MTG3, ...) ----
// Uses the same nx1..nx8 colour flags (1 = candle closed in the trade direction). nx1 = trade candle, nx2 = MTG1 candle.
$waitAfter = null;
if ($useCtx && $hasNx) {
    $waitAfter = ['check' => [0, 0], 'next' => [], 'first' => [], 'ladder' => []];
    $mult = (1 + $payout) / $payout;                     // stake multiplier that makes every ladder win net +payout
    foreach ([1, 2] as $ci) { for ($k = 3; $k <= 8; $k++) $waitAfter['next'][$ci][$k] = ['w' => 0, 'n' => 0, 'pp' => [[0, 0], [0, 0]]]; $waitAfter['first'][$ci] = ['n' => 0, 'none' => 0, 'nodata' => 0, 'at' => array_fill(3, 6, 0)]; }
    for ($L = 0; $L <= 5; $L++) $waitAfter['ladder'][$L] = ['w' => 0, 'n' => 0, 'pp' => [[0, 0], [0, 0]], 'sum' => 0.0];
    foreach ($trades as $t) {
        if ($policyFilter && !$policyFilter($t)) continue;
        $nx = $t['nx']; $ci = $t['ci']; $per = $t['ts'] < $splitTs ? 0 : 1;
        // self-check: nx1 / nx2 must reproduce the stored Direct / MTG1 / loss class
        if (($nx[1] ?? -1) >= 0 && ($nx[2] ?? -1) >= 0) {
            $exp = $nx[1] === 1 ? 0 : ($nx[2] === 1 ? 1 : 2);
            $waitAfter['check'][1]++; if ($exp === $ci) $waitAfter['check'][0]++;
        }
        if ($ci === 1 || $ci === 2) {
            // each later candle on its own: would a single bet on candle k (3..8) have won?
            for ($k = 3; $k <= 8; $k++) {
                $v = $nx[$k] ?? -1; if ($v < 0) continue;
                $s = &$waitAfter['next'][$ci][$k]; $s['n']++; $s['w'] += $v; $s['pp'][$per][1]++; $s['pp'][$per][0] += $v; unset($s);
            }
            // first candle from 3 on that goes your way (= how long you would have had to keep waiting)
            $f = &$waitAfter['first'][$ci]; $f['n']++; $found = false;
            for ($k = 3; $k <= 8; $k++) { $v = $nx[$k] ?? -1; if ($v < 0) { $f['nodata']++; $found = true; break; } if ($v === 1) { $f['at'][$k]++; $found = true; break; } }
            if (!$found) $f['none']++;
            unset($f);
        }
        // martingale ladder over ALL trades (you cannot know the class before entering): stop after level L (0 = Direct only, 1 = MTG1 = today)
        for ($L = 0; $L <= 5; $L++) {
            $res = null;
            for ($k = 1; $k <= $L + 1; $k++) { $v = $nx[$k] ?? -1; if ($v < 0) { $res = -1; break; } if ($v === 1) { $res = 1; break; } }
            if ($res === -1) continue;
            $win = $res === 1 ? 1 : 0;
            $lossCost = 0.0; for ($i = 0; $i <= $L; $i++) $lossCost += $mult ** $i;
            $pnl = $win ? $payout : -$lossCost;
            $s = &$waitAfter['ladder'][$L]; $s['n']++; $s['w'] += $win; $s['sum'] += $pnl; $s['pp'][$per][1]++; $s['pp'][$per][0] += $pnl; $s['cost'] = $lossCost; unset($s);
        }
    }
    $waitAfter['mult'] = $mult;
}

$yearMix = [];
foreach ($trades as $t) { $y = date('Y', $t['ts']); if (!isset($yearMix[$y])) $yearMix[$y] = [0, 0, 0]; $yearMix[$y][$t['ci']]++; }
ksort($yearMix);

// ---- cheat sheet: buckets on the same side of their period average in BOTH the old and the new period ----
$cheat = [];
$b0g = array_sum($periodBase[0]) ? $periodBase[0][0] / array_sum($periodBase[0]) : 0; $b1g = array_sum($periodBase[1]) ? $periodBase[1][0] / array_sum($periodBase[1]) : 0;
foreach ($usable as $f) {
    foreach ($tables[$f] as $k => $v) {
        $n = $v['D'] + $v['M'] + $v['L']; if ($n < $minN) continue;
        $p0n = array_sum($v['p'][0]); $p1n = array_sum($v['p'][1]); if ($p0n < 20 || $p1n < 20) continue;
        $tr = $v['p'][0][0] / $p0n; $te = $v['p'][1][0] / $p1n;
        $side = ($tr > $b0g && $te > $b1g) ? 1 : (($tr < $b0g && $te < $b1g) ? -1 : 0);
        if (!$side) continue;
        [$lo, $hi] = wilson($v['D'], $n); $wins = $v['D'] + $v['M'];
        $cheat[] = ['f' => $f, 'k' => $k, 'n' => $n, 'd' => $v['D'] / $n, 'lo' => $lo, 'hi' => $hi, 'tr' => $tr, 'te' => $te, 'side' => $side, 'ms' => $wins ? $v['M'] / $wins : 0];
    }
}
usort($cheat, function ($a, $b) { return $b['d'] <=> $a['d']; });
$cheatBest = array_slice(array_values(array_filter($cheat, function ($c) { return $c['side'] === 1; })), 0, 20);
$cheatWorst = array_slice(array_reverse(array_values(array_filter($cheat, function ($c) { return $c['side'] === -1; }))), 0, 20);

// ---- regime matrix: Direct win and each wait-policy inside every market regime ----
$regDims = [
    ['adx14', 'ADX(14) trend strength', [20, 30], ['range-bound (<20)', 'mixed (20-30)', 'trending (>30)']],
    ['chop14', 'Choppiness index (14)', [38.2, 61.8], ['trending (<38)', 'mixed', 'range-bound (>62)']],
    ['pre_er24', 'Efficiency ratio, 24 candles before the setup', [0.2, 0.4], ['choppy (<0.2)', 'mixed', 'directional (>0.4)']],
    ['er96', 'Efficiency ratio, 96 candles before the setup', [0.1, 0.25], ['choppy (<0.1)', 'mixed', 'directional (>0.25)']],
    ['vr8', 'Variance ratio q=8 (random-walk test)', [0.9, 1.1], ['mean-reverting (<0.9)', 'random-like', 'trending (>1.1)']],
    ['pre_comp', 'Range squeeze (last 24 vs previous 48 candles)', [0.8, 1.2], ['squeeze (<0.8)', 'normal', 'expansion (>1.2)']],
    ['range_touch48', 'Range-bound quality (edge tests per candle)', [0.5, 1.0], ['weakly ranged', 'ranged', 'strongly ranged']],
    ['pre_brk3', 'Setup formed inside or outside the prior range', [0], ['inside the prior range', 'broke out of it']],
    ['atr_pct', 'Volatility percentile', [0.33, 0.67], ['low volatility', 'medium', 'high volatility']],
    ['rv_ratio', 'Volatility trend (12 vs 96 candles)', [0.8, 1.25], ['calming down', 'normal', 'heating up']],
    ['htf_dir3', 'Last 3 hours versus your bet', [-1.5, 1.5], ['against the bet', 'mixed', 'with the bet']],
    ['nw_prev', 'Minutes since the last news event', [30, 120], ['within 30 min', '30-120 min', 'later / none']],
    ['hour', 'Session (IST hour)', [15, 18], ['London morning (12-14)', 'London + US pre (15-17)', 'US overlap (18-20)']],
];
$regOut = [];
foreach ($regDims as $di => [$key, $title, $cuts, $names]) {
    $rows = []; foreach ($names as $ci => $nm) $rows[$ci] = ['n' => 0, 'A' => [0, 0], 'B' => [0, 0], 'C' => [0, 0], 'E' => [0, 0]];
    $seenAny = false;
    foreach ($trades as $t) {
        $v = $key === 'hour' ? (float)(int)substr($t['t'], 11, 2) : ($t['num'][$key] ?? null);
        if ($v === null) continue;
        $seenAny = true; $ci = 0; foreach ($cuts as $cu) if ($v >= $cu) $ci++;
        $rows[$ci]['n']++; $rows[$ci]['A'][1]++; if ($t['cls'] === 'D') $rows[$ci]['A'][0]++;
        $nx = $t['nx'];
        if (($nx[2] ?? -1) >= 0) { $rows[$ci]['B'][1]++; if ($nx[2] === 1) $rows[$ci]['B'][0]++; }
        if (($nx[1] ?? -1) === 0 && ($nx[2] ?? -1) >= 0) { $rows[$ci]['C'][1]++; if ($nx[2] === 1) $rows[$ci]['C'][0]++; }
        if (($nx[1] ?? -1) === 0 && ($nx[2] ?? -1) === 0 && ($nx[3] ?? -1) >= 0) { $rows[$ci]['E'][1]++; if ($nx[3] === 1) $rows[$ci]['E'][0]++; }
    }
    if ($seenAny) $regOut[] = ['title' => $title, 'names' => $names, 'rows' => $rows];
}

$presets = [
    'range-bound market (ADX<20, choppy)' => 'adx14<20; chop14>55',
    'mean-reverting regime (variance ratio < 0.95)' => 'vr8<0.95',
    'setup inside the prior range' => 'pre_brk3<0',
    'only above-normal volatility' => 'vol>=1.0',
    'volatility 1.1x+ and hours 19-20' => 'vol>=1.1; hour in 19,20',
    'small trend-side wick on C4' => 'wtf4<0.15',
    'strong C3 (body > 70% of range)' => 'body3>=0.7',
    'avoid Mondays' => 'dow!=1',
    'shallow pullback' => 'depth<0.5',
    'WEAK setups only (50% NOT touched) - then see section 5' => 'touch50=0',
    'setups where the 50% WAS touched' => 'touch50=1',
    'no CAD-quote pairs' => 'quote != CAD',
    'first signal of the day only' => 'nth_today<1',
    'within 30 min after news' => 'nw_prev<30',
    'not within 15 min before big news' => 'nw_next3>=15',
    'oversold (RSI 14 below 30)' => 'rsi14<30',
    'stretched below Bollinger band' => 'bb_pctb<0',
    'strong trend against bet (ADX above 30)' => 'adx14>30',
];
?><!doctype html>
<html><head><meta charset="utf-8"><title>Upgrade V2 MTG1 Lab</title>
<style>
body{font:14px Arial;margin:24px;background:#fafafa;color:#222}
h2{margin:0 0 4px} h3{margin:30px 0 8px} h4{margin:20px 0 6px} .sub{color:#666;margin-bottom:12px}
form{background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 14px;margin-bottom:14px}
form label{margin-right:14px;font-size:13px;display:inline-block;margin-bottom:4px} input,select,textarea{padding:5px;margin-left:4px} button{padding:6px 14px}
.card{display:inline-block;background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 16px;margin:0 10px 10px 0;min-width:150px;vertical-align:top}
.card b{display:block;font-size:22px} .card small{color:#666}
table{border-collapse:collapse;background:#fff} th,td{border:1px solid #ddd;padding:5px 9px;font-size:13px;text-align:right}
th{background:#222;color:#fff} td.k,th.k{text-align:left}
.bar{position:relative;width:150px;height:12px;background:#eee;border-radius:6px;display:inline-block;vertical-align:middle}
.bar i{position:absolute;top:0;bottom:0;border-radius:6px;background:#90caf9}
.bar u{position:absolute;top:-2px;bottom:-2px;width:2px;background:#c62828}
.good{background:#e6f6e6;color:#1b7f3b;font-weight:bold}.bad{background:#fde8e8;color:#b00020;font-weight:bold}.mid{color:#b26a00}.na{color:#999}.muted{color:#777;font-size:12px;font-weight:normal}
.note{background:#fff3cd;border:1px solid #e6d28a;padding:8px 10px;margin:10px 0;font-size:13px}
.neg{color:#b00020}
.tag{font-size:11px;background:#eee;border-radius:4px;padding:1px 6px;color:#555;margin-left:6px}
a.pre{display:inline-block;background:#eef3fb;border:1px solid #c9d7ee;border-radius:12px;padding:2px 10px;margin:2px 4px 2px 0;font-size:12px;text-decoration:none;color:#1a4b9c}
textarea{width:480px;height:54px;font:13px Consolas,monospace;vertical-align:top}
code{background:#eee;padding:1px 4px;border-radius:3px}
</style></head><body>
<div class="sub" style="margin-bottom:6px">View: <b>Candle &amp; rule lab</b> | <a href="?view=explore">Pattern explorer (news, sequence, patterns, look-alikes)</a> | <a href="?view=scan&amp;budget=40">Entry-path scanner (one-off, adds consolidation / streak data)</a> | <a href="?view=adv">Advanced statistics (research-grade)</a></div>
<h2>MTG1 lab v2 - what makes a trade win directly?</h2>
<div class="sub">Every property is known at entry time, so a filter built from it is usable live. Read-only; times IST.
"Direct-only" = you take only the first trade candle (lose 1 stake if it fails); "Full" = with the MTG1 second attempt (size <?= $h($mtg) ?>x).
Candle shapes are measured relative to the trend: <b>trend-side wick</b> = wick on the side the C1-C3 trend was running (upper wick for UP trades), <b>counter-side wick</b> = the other side.</div>

<form method="get">
  <input type="hidden" name="go" value="1">
  <label>Payout <input name="payout" size="4" value="<?= $h($payout) ?>"></label>
  <label>MTG1 size <input name="mtg" size="3" value="<?= $h($mtg) ?>"></label>
  <label>Min trades per bucket <input name="min_n" size="4" value="<?= $h($minN) ?>"></label>
  <label>Learn rules before <input type="date" name="split" value="<?= $h($split) ?>" title="rules are learned on trades before this date and tested on trades from it"></label>
  <label>Max rules <input name="rules" size="2" value="<?= $h($maxRules) ?>"></label>
  <label>Detail tables for top <input name="show" size="2" value="<?= $h($showTop) ?>"> properties</label>
  <label><input type="checkbox" name="combos" value="1"<?= $combos ? ' checked' : '' ?>> also try 2-property rules (slower)</label>
  <input type="hidden" name="rule" value="<?= $h($ruleTxt) ?>"><input type="hidden" name="mode" value="<?= $h($ruleMode) ?>">
  <button>Analyse</button> <a href="?<?= $h(http_build_query(array_merge($_GET, ['csv' => 1]))) ?>">download all trades + features (CSV)</a>
</form>
<?php if ($err): ?><div class="note">SQL error: <?= $h($err) ?></div><?php endif; ?>
<?php if ($dupSkipped): ?><div class="note"><?= $h($dupSkipped) ?> duplicate rows (same pair and same signal time) were ignored here. They exist in your database - find them with the query in the README / health.php.</div><?php endif; ?>
<?php if ($N < 100): ?><div class="note">Only <?= $h($N) ?> resolved trades with candle data - run more of the backfill first.</div><?php endif; ?>
<?php if ($useCtx): ?><div class="note"><b>Entry-path data is ON:</b> the properties tagged "entry path" (streak shape, exhaustion, last-hour / last-5-hour trend, position in the day's range) come from <code>entry_context.csv</code>.
<?= $ctxMissing ? $h($ctxMissing) . ' stored trades have no entry-path row yet (scan not finished, or the result differs) and are left out. ' : '' ?>
<?php if ($ctxN): ?><br><b>Self-check:</b> the real candle colours after the trigger reproduce the stored result in <?= $pct($ctxAgree / $ctxN, 1) ?> of <?= $h($ctxN) ?> trades (Direct vs not) and <?= $ctxN2 ? $pct($ctxAgree2 / $ctxN2, 1) : '-' ?> of <?= $h($ctxN2) ?> non-Direct trades (MTG1 vs loss). Both should be about 100%.<?php endif; ?>
<a href="?<?= $h(http_build_query(array_merge($_GET, ['noctx' => 1]))) ?>">analyse without it</a></div>
<?php elseif (!empty($_GET['noctx'])): ?><div class="note">Entry-path data switched off. <a href="?<?= $h(http_build_query(array_diff_key($_GET, ['noctx' => 1]))) ?>">switch on</a></div>
<?php else: ?><div class="note">No entry-path data yet. Run the <a href="?view=scan&amp;budget=40">entry-path scanner</a> once (it re-reads the candle files only for days with stored trades, ~20-40 minutes) to add streak / exhaustion / 1h-5h trend / day-range properties here (consolidation before the setup too) - the part of the picture the database does not keep.</div><?php endif; ?>

<div>
  <div class="card">resolved trades<b><?= $h($N) ?></b><small>win or loss</small></div>
  <div class="card">Direct wins<b><?= $pct($baseDirect) ?></b><small><?= $h($base['D']) ?> trades - break-even <?= $pct($beDirect) ?></small></div>
  <div class="card">needed MTG1<b><?= $pct($N ? $base['M'] / $N : null) ?></b><small><?= $h($base['M']) ?> trades (<?= $pct($baseMshare, 0) ?> of all wins)</small></div>
  <div class="card">full losses<b><?= $pct($N ? $base['L'] / $N : null) ?></b><small><?= $h($base['L']) ?> trades</small></div>
  <div class="card">expectancy / trade<b><?= number_format($evDirect($base['D'], $base['M'], $base['L']), 3) ?></b><small>Direct-only | Full: <?= number_format($evFull($base['D'], $base['M'], $base['L']), 3) ?> stakes</small></div>
</div>

<h3>A. Manual rule tester - try your own idea</h3>
<form method="get">
  <input type="hidden" name="go" value="1">
  <input type="hidden" name="payout" value="<?= $h($payout) ?>"><input type="hidden" name="mtg" value="<?= $h($mtg) ?>"><input type="hidden" name="min_n" value="<?= $h($minN) ?>">
  <input type="hidden" name="split" value="<?= $h($split) ?>"><input type="hidden" name="rules" value="<?= $h($maxRules) ?>"><input type="hidden" name="show" value="<?= $h($showTop) ?>">
  <?php if ($combos): ?><input type="hidden" name="combos" value="1"><?php endif; ?>
  <label>Rule <textarea name="rule" placeholder="vol>=1.1; hour in 19,20; wtf4<0.15"><?= $h($ruleTxt) ?></textarea></label>
  <label><select name="mode"><option value="keep"<?= $ruleMode === 'keep' ? ' selected' : '' ?>>trade ONLY when all conditions hold</option><option value="skip"<?= $ruleMode === 'skip' ? ' selected' : '' ?>>SKIP when all conditions hold</option></select></label>
  <button>Test rule</button>
  <div class="sub" style="margin:6px 0 0">Conditions separated by <code>;</code>. Operators: <code>&lt; &lt;= &gt; &gt;= = != in</code>. Examples:
  <?php foreach ($presets as $lbl => $r): ?><a class="pre" href="?<?= $h(http_build_query(array_merge($_GET, ['rule' => $r, 'mode' => 'keep', 'go' => 1]))) ?>"><?= $h($lbl) ?></a><?php endforeach; ?></div>
  <div class="sub" style="margin:6px 0 0">Names: <?= $h(implode(', ', array_merge(['hour', 'dow (1=Mon)', 'pull', 'span', 'pair', 'quote', 'base', 'case', 'dir'], $numKeys))) ?></div>
</form>
<?php foreach ($ruleErrs as $e): ?><div class="note"><?= $h($e) ?></div><?php endforeach; ?>
<?php if ($manual): ?>
<table><tr><th class="k">period</th><th class="k">trades</th><th>count</th><th>share</th><th>Direct %</th><th>95% range</th><th>MTG1 %</th><th>loss %</th><th>Direct-only EV/trade</th><th>Direct-only total</th><th>Full EV/trade</th><th>Full total</th></tr>
<?php foreach ($manual['sets'] as $lbl => $g): foreach ([['all', 'all trades'], ['take', 'TAKEN by rule'], ['skip', 'skipped']] as [$key, $what]): $s = $g[$key]; [$lo, $hi] = wilson($s['D'], $s['n']); ?>
<tr><td class="k"><?= $what === 'all trades' ? '<b>' . $h($lbl) . '</b>' : '' ?></td><td class="k"><?= $h($what) ?></td><td><?= $h($s['n']) ?></td>
    <td><?= $g['all']['n'] ? $pct($s['n'] / $g['all']['n'], 0) : '—' ?></td>
    <td><b><?= $pct($s['dr']) ?></b></td><td><?= $s['n'] ? $pct($lo) . ' – ' . $pct($hi) : '—' ?></td>
    <td><?= $pct($s['n'] ? $s['M'] / $s['n'] : null) ?></td><td><?= $pct($s['n'] ? $s['L'] / $s['n'] : null) ?></td>
    <td class="<?= $s['n'] ? ($s['evd'] >= 0 ? 'good' : 'bad') : 'na' ?>"><?= number_format($s['evd'], 3) ?></td><td><?= number_format($s['evd'] * $s['n'], 1) ?></td>
    <td class="<?= $s['n'] ? ($s['evf'] >= 0 ? 'good' : 'bad') : 'na' ?>"><?= number_format($s['evf'], 3) ?></td><td><?= number_format($s['evf'] * $s['n'], 1) ?></td></tr>
<?php endforeach; endforeach; ?></table>
<?php $tt = $manual['sets']['TEST (from ' . $split . ')']['take']; [$tlo, $thi] = wilson($tt['D'], $tt['n']); ?>
<div class="note"><b>Verdict on unseen data:</b>
<?php if ($tt['n'] < 30): ?>the rule takes only <?= $h($tt['n']) ?> TEST trades - too few to judge.
<?php elseif ($tlo > $beDirect): ?>TEST Direct rate <?= $pct($tt['dr']) ?> with the whole 95% range (<?= $pct($tlo) ?>-<?= $pct($thi) ?>) above break-even <?= $pct($beDirect) ?> - a real candidate. Check the per-year table below.
<?php elseif ($tt['dr'] > $beDirect): ?>TEST Direct rate <?= $pct($tt['dr']) ?> is above break-even <?= $pct($beDirect) ?>, but the range (<?= $pct($tlo) ?>-<?= $pct($thi) ?>) still includes losing values - promising, not proven. Wait for more data.
<?php else: ?>TEST Direct rate <?= $pct($tt['dr']) ?> is <b>below</b> break-even <?= $pct($beDirect) ?>. This rule does not make the strategy profitable on data it was not tuned on.
<?php endif; ?></div>
<h4>The same rule, year by year</h4>
<table><tr><th>year</th><th>all trades</th><th>Direct % (all)</th><th>taken</th><th>Direct % (taken)</th><th>Direct-only EV/trade (taken)</th></tr>
<?php foreach ($manual['years'] as $y => [$a, $k]): $na = array_sum($a); $nk = array_sum($k); ?>
<tr><td><?= $h($y) ?></td><td><?= $na ?></td><td><?= $pct($na ? $a[0] / $na : null) ?></td><td><?= $nk ?></td>
    <td class="<?= $nk >= 20 ? ($k[0] / $nk > $beDirect ? 'good' : 'bad') : 'na' ?>"><?= $pct($nk ? $k[0] / $nk : null) ?></td>
    <td><?= $nk ? number_format($evDirect($k[0], $k[1], $k[2]), 3) : '—' ?></td></tr>
<?php endforeach; ?></table>
<div class="sub" style="margin-top:6px">A rule you can trust is above break-even (green) in most years, not just in one lucky stretch.</div>
<?php elseif (!$ruleErrs): ?>
<div class="sub">Type a rule above (or click an example) to see how it would have done on the old trades (train) and on newer, unseen trades (TEST).</div>
<?php endif; ?>

<h3>1. Which properties matter? (ranking)</h3>
<table><tr><th class="k">property</th><th class="k">group</th><th>z: Direct share</th><th>z: MTG1 share of wins</th><th>z: 2nd candle wins after 1st failed</th><th class="k">meaning</th></tr>
<?php foreach ($rankD as $f => $z): $zm = $rankM[$f]; $zl = $rankML[$f]; ?>
<tr><td class="k"><?= $h($featMeta[$f][0]) ?><span class="tag"><?= $h($featMeta[$f][1]) ?></span></td><td class="k"><?= $h($featMeta[$f][1] === 'signal' || $featMeta[$f][1] === 'entry' ? $featMeta[$f][1] : $featMeta[$f][1]) ?></td>
    <td><b><?= number_format($z, 1) ?></b></td><td><b><?= number_format($zm, 1) ?></b></td><td><b><?= number_format($zl, 1) ?></b></td>
    <td class="k <?= max($z, $zm, $zl) >= 3 ? 'good' : (max($z, $zm, $zl) >= 1.5 ? 'mid' : 'na') ?>"><?= max($z, $zm, $zl) >= 3 ? 'clearly changes the outcome mix' : (max($z, $zm, $zl) >= 1.5 ? 'maybe - needs more data' : 'looks like random noise') ?></td></tr>
<?php endforeach; ?></table>
<?php if ($constant): ?><div class="sub" style="margin-top:6px">Left out (only one usable bucket, nothing to compare): <?= $h(implode(', ', array_map(function ($f) use ($featMeta) { return $featMeta[$f][0]; }, $constant))) ?></div><?php endif; ?>
<div class="sub" style="margin-top:6px">z compares how much the outcome mix differs between the buckets of a property with how much random luck alone would move it (chi-square, corrected for the number of buckets).
<b>z: Direct share</b> = does it change the share of first-candle wins; <b>z: MTG1 share of wins</b> = among winners only, does it change how many needed the 2nd attempt. z &ge; 3 is hard to explain by luck; around 0 = no information.
With ~45 properties tested, one or two reaching z = 2 by luck alone is normal - only z &ge; 3 counts.</div>

<h3>2. What do MTG1 trades look like? (Direct vs MTG1 vs full-loss profile)</h3>
<table><tr><th class="k">property</th><th>median: Direct</th><th>median: MTG1</th><th>median: loss</th><th>t: Direct vs MTG1</th><th>t: Direct vs loss</th><th class="k">reading</th></tr>
<?php foreach ($prof as $f => $p): $t1 = $p['tDM']; $t2 = $p['tDL'];
      $rd = abs($t1) >= 3 ? ($t1 > 0 ? 'Direct trades have MORE of this than MTG1 trades' : 'Direct trades have LESS of this than MTG1 trades') : (abs($t2) >= 3 ? ($t2 > 0 ? 'Direct trades have more than losers' : 'Direct trades have less than losers') : 'no real difference'); ?>
<tr><td class="k"><?= $h($featMeta[$f][0]) ?></td><td><?= $pm($p['D']['med']) ?></td><td><?= $pm($p['M']['med']) ?></td><td><?= $pm($p['L']['med']) ?></td>
    <td class="<?= abs($t1) >= 3 ? 'good' : 'na' ?>"><?= number_format($t1, 1) ?></td><td class="<?= abs($t2) >= 3 ? 'good' : 'na' ?>"><?= number_format($t2, 1) ?></td>
    <td class="k <?= abs($t1) >= 3 || abs($t2) >= 3 ? 'mid' : 'na' ?>"><?= $h($rd) ?></td></tr>
<?php endforeach; ?></table>
<div class="sub" style="margin-top:6px">Medians show the typical value for each outcome. |t| &ge; 3 (highlighted) means the difference is too large to be luck. Sorted by the Direct-vs-MTG1 difference. This is the quickest way to read "what is common in MTG1 trades".</div>

<h3>3. Learned "do not trade" rules - tested on data the rules never saw</h3>
<div class="sub">Rules are learned on trades <b>before <?= $h($split) ?></b> (<?= $h($S['trainAll']['n']) ?> trades) and then applied to trades <b>from <?= $h($split) ?></b> (<?= $h($S['testAll']['n']) ?> trades).
Only buckets (<?= $combos ? 'one property or a pair of properties' : 'one property' ?>) whose Direct win rate is <i>provably</i> below break-even (<?= $pct($beDirect) ?>; whole 95% range) with at least <?= $h($minN) ?> trades are removed, best first;
a rule that would remove more than 60% of the remaining trades is never taken.</div>
<?php if (!$rules): ?>
<div class="note">No bucket is provably losing as a direct bet with these settings (lower "min trades" or move the date). That itself is information: nothing simple separates good from bad entries yet.</div>
<?php else: ?>
<table><tr><th>#</th><th class="k">skip trades where...</th><th>train trades removed</th><th>stakes saved (train)</th><th>test trades hit</th><th>test Direct rate</th><th class="k">held in test?</th></tr>
<?php foreach ($rules as $i => $rl): $ts = $rl['test']; ?>
<tr><td><?= $i + 1 ?></td><td class="k"><b><?= $h($ruleName($rl['c'])) ?></b></td>
    <td><?= $h($rl['train_drop']) ?></td><td><?= number_format($rl['gain'], 1) ?></td>
    <td><?= $h($ts['n']) ?></td><td><?= $pct($ts['dr']) ?></td>
    <td class="k <?= $ts['n'] < 15 ? 'na' : ($ts['dr'] < $beDirect ? 'good' : 'bad') ?>"><?= $ts['n'] < 15 ? 'too few to tell' : ($ts['dr'] < $beDirect ? 'yes - still losing' : 'no - recovered') ?></td></tr>
<?php endforeach; ?></table>

<h4>Result with all rules applied</h4>
<table><tr><th class="k">period</th><th class="k">trades taken</th><th>trades</th><th>Direct %</th><th>needed MTG1 %</th><th>loss %</th><th>Direct-only EV/trade</th><th>Direct-only total</th><th>Full-martingale EV/trade</th><th>Full total</th></tr>
<?php foreach ([['Train (learned on)', 'trainAll', 'trainKept'], ['TEST (unseen)', 'testAll', 'testKept']] as [$lbl, $a, $b]): foreach ([[$a, 'all trades'], [$b, 'with rules']] as [$key, $what]): $s = $S[$key]; ?>
<tr><td class="k"><?= $what === 'all trades' ? $h($lbl) : '' ?></td><td class="k"><?= $h($what) ?></td><td><?= $h($s['n']) ?></td>
    <td><b><?= $pct($s['dr']) ?></b></td><td><?= $pct($s['n'] ? $s['M'] / $s['n'] : null) ?></td><td><?= $pct($s['n'] ? $s['L'] / $s['n'] : null) ?></td>
    <td class="<?= $s['evd'] >= 0 ? 'good' : 'bad' ?>"><?= number_format($s['evd'], 3) ?></td><td><?= number_format($s['evd'] * $s['n'], 1) ?></td>
    <td class="<?= $s['evf'] >= 0 ? 'good' : 'bad' ?>"><?= number_format($s['evf'], 3) ?></td><td><?= number_format($s['evf'] * $s['n'], 1) ?></td></tr>
<?php endforeach; endforeach; ?></table>
<div class="note"><b>How to judge it:</b> the TEST rows are the honest ones. The rules are worth using only if "with rules" beats "all trades" on the TEST rows (higher EV/trade and a higher Direct %).
Improvement on Train is expected by construction. With many candidate buckets some rules always look good by chance - rules marked "yes - still losing" are the ones to trust.</div>
<?php endif; ?>

<h3>4. Properties in detail (top <?= $h($showTop) ?> by signal strength)</h3>
<div class="sub">Green = Direct share is clearly <i>above</i> the overall <?= $pct($baseDirect) ?> (whole 95% range above it), red = clearly below. The red line on the bar is the Direct-only break-even (<?= $pct($beDirect) ?>).
<b>Train %</b> / <b>Test %</b> = Direct share in the old and the newer period (split <?= $h($split) ?>); "stable" means the bucket is on the same side of its period's average in both - a real effect keeps its sign.</div>
<?php $shown = 0; foreach ($rankD as $f => $z): if (++$shown > $showTop) break; $b = $tables[$f]; ?>
<h4><?= $h($featMeta[$f][0]) ?> <span class="tag"><?= $h($featMeta[$f][1]) ?></span> <span class="tag">z = <?= number_format($z, 1) ?></span> <span class="tag">z MTG1 = <?= number_format($rankM[$f], 1) ?></span></h4>
<table><tr><th class="k">bucket</th><th>trades</th><th>Direct</th><th>MTG1</th><th>loss</th><th>Direct %</th><th>MTG1 % of wins</th><th>95% range</th><th>Direct % vs break-even</th><th>Train %</th><th>Test %</th><th>Direct-only EV</th><th>Full EV</th><th class="k">vs overall</th><th class="k">stable?</th></tr>
<?php foreach ($b as $k => $v): $n = $v['D'] + $v['M'] + $v['L']; [$lo, $hi] = wilson($v['D'], $n);
      $cl = $n < $minN ? 'na' : ($lo > $baseDirect ? 'good' : ($hi < $baseDirect ? 'bad' : 'mid'));
      $tx = $n < $minN ? 'few trades' : ($lo > $baseDirect ? 'more Direct wins' : ($hi < $baseDirect ? 'fewer Direct wins' : 'same'));
      $p0n = array_sum($v['p'][0]); $p1n = array_sum($v['p'][1]);
      $tr = $p0n ? $v['p'][0][0] / $p0n : null; $te = $p1n ? $v['p'][1][0] / $p1n : null;
      $b0 = array_sum($periodBase[0]) ? $periodBase[0][0] / array_sum($periodBase[0]) : 0; $b1 = array_sum($periodBase[1]) ? $periodBase[1][0] / array_sum($periodBase[1]) : 0;
      if ($p0n < 15 || $p1n < 15) { $st = 'few trades'; $sc = 'na'; }
      elseif (($tr > $b0) === ($te > $b1)) { $st = ($tr > $b0) ? 'stable (better)' : 'stable (worse)'; $sc = ($tr > $b0) ? 'good' : 'bad'; }
      else { $st = 'flips'; $sc = 'mid'; }
      $wins = $v['D'] + $v['M']; ?>
<tr><td class="k"><?= $h($k) ?></td><td><?= $n ?></td><td><?= $v['D'] ?></td><td><?= $v['M'] ?></td><td><?= $v['L'] ?></td>
    <td><b><?= $pct($n ? $v['D'] / $n : null) ?></b></td><td><?= $pct($wins ? $v['M'] / $wins : null, 0) ?></td><td><?= $pct($lo) ?> – <?= $pct($hi) ?></td>
    <td style="text-align:left"><span class="bar"><i style="left:<?= round(100 * $lo, 1) ?>%;width:<?= max(1, round(100 * ($hi - $lo), 1)) ?>%"></i><u style="left:<?= round(100 * $beDirect, 1) ?>%"></u></span></td>
    <td><?= $pct($tr) ?></td><td><?= $pct($te) ?></td>
    <td class="<?= $evDirect($v['D'], $v['M'], $v['L']) >= 0 ? '' : 'neg' ?>"><?= number_format($evDirect($v['D'], $v['M'], $v['L']), 3) ?></td>
    <td><?= number_format($evFull($v['D'], $v['M'], $v['L']), 3) ?></td><td class="k <?= $cl ?>"><?= $tx ?></td><td class="k <?= $sc ?>"><?= $st ?></td></tr>
<?php endforeach; ?></table>
<?php endforeach; ?>

<?php if ($waitAfter): $wa = $waitAfter; $clsName = [1 => 'MTG1 wins', 2 => 'Losses']; ?>
<h3>5a. MTG1 wins and losses - what if you had kept waiting?</h3>
<?php if ($policyFilter): ?><div class="note"><b>Filtered</b> by your rule (<code><?= $h($ruleTxt) ?></code>).</div><?php endif; ?>
<div class="sub">Candle 1 = trade candle, candle 2 = MTG1 candle. For every stored MTG1 win and loss, the real candles 3-8 after entry are checked: did they close in your trade direction?
Self-check: candles 1-2 reproduce the stored Direct / MTG1 / loss result in <b><?= $pct($wa['check'][1] ? $wa['check'][0] / $wa['check'][1] : null) ?></b> of <?= $wa['check'][1] ?> trades (should be ~100%; news-blocked trade candles can shift a few).
Candles are followed even after 21:30 IST, so a few late trades include candles you could not have traded.</div>

<table><tr><th class="k">group</th><?php for ($k = 3; $k <= 8; $k++): ?><th>candle <?= $k ?><br><span class="muted"><?= $k === 3 ? 'MTG2' : 'MTG' . ($k - 1) ?></span></th><?php endfor; ?></tr>
<?php foreach ([1, 2] as $ci): ?>
<tr><td class="k"><b><?= $clsName[$ci] ?></b> - win % of a single bet on that candle</td>
<?php for ($k = 3; $k <= 8; $k++): $s = $wa['next'][$ci][$k]; $r = $s['n'] ? $s['w'] / $s['n'] : null; [$lo, $hi] = wilson($s['w'], $s['n']); ?>
<td class="<?= $s['n'] < 50 ? '' : ($lo > $beDirect ? 'good' : ($hi < $beDirect ? 'bad' : '')) ?>"><b><?= $pct($r) ?></b><br><span class="muted">n=<?= $s['n'] ?>, old <?= $pct($s['pp'][0][1] ? $s['pp'][0][0] / $s['pp'][0][1] : null) ?> / new <?= $pct($s['pp'][1][1] ? $s['pp'][1][0] / $s['pp'][1][1] : null) ?></span></td>
<?php endfor; ?></tr>
<?php endforeach; ?></table>
<div class="note">Green = the whole 95% range is above the single-bet break-even <?= $pct($beDirect) ?> (payout <?= $h($payout) ?>); red = whole range below. For <b>losses</b>, "candle 3" is exactly an MTG2 step. For <b>MTG1 wins</b> it is a fresh bet right after the win.</div>

<table><tr><th class="k">group</th><th>trades</th><?php for ($k = 3; $k <= 8; $k++): ?><th>first turn on candle <?= $k ?></th><?php endfor; ?><th>still not by 8</th><th>cum. by candle 4</th><th>cum. by candle 8</th></tr>
<?php foreach ([1, 2] as $ci): $f = $wa['first'][$ci]; $base = $f['n'] - $f['nodata']; $cum = 0; ?>
<tr><td class="k"><?= $clsName[$ci] ?></td><td><?= $base ?></td>
<?php for ($k = 3; $k <= 8; $k++): ?><td><?= $pct($base ? $f['at'][$k] / $base : null) ?></td><?php endfor; ?>
<td><?= $pct($base ? $f['none'] / $base : null) ?></td><td><?= $pct($base ? ($f['at'][3] + $f['at'][4]) / $base : null) ?></td><td><b><?= $pct($base ? ($base - $f['none']) / $base : null) ?></b></td></tr>
<?php endforeach; ?></table>
<div class="note">"First turn" = first candle from candle 3 on that closes your way. The cumulative columns look great almost always, because ANY run of candles turns sooner or later. They are not profit. Profit is in the ladder below, which pays for every lost step.</div>

<table><tr><th class="k">stop after</th><th>series</th><th>series won</th><th>loss costs</th><th>EV per series (base stake 1)</th><th>old EV</th><th>new EV</th><th class="k">verdict</th></tr>
<?php foreach ($wa['ladder'] as $L => $s): if (!$s['n']) continue; $ev = $s['sum'] / $s['n'];
      $e0 = $s['pp'][0][1] ? $s['pp'][0][0] / $s['pp'][0][1] : null; $e1 = $s['pp'][1][1] ? $s['pp'][1][0] / $s['pp'][1][1] : null; ?>
<tr<?= $L === 1 ? ' style="font-weight:bold"' : '' ?>><td class="k"><?= $L === 0 ? 'Direct only (no MTG)' : 'MTG' . $L . ($L === 1 ? ' (today)' : '') ?></td><td><?= $s['n'] ?></td><td><?= $pct($s['w'] / $s['n']) ?></td><td><?= number_format($s['cost'] ?? 0, 2) ?></td>
<td class="<?= $ev >= 0 ? 'good' : 'bad' ?>"><?= sprintf('%+.3f', $ev) ?></td><td><?= $e0 === null ? '—' : sprintf('%+.3f', $e0) ?></td><td><?= $e1 === null ? '—' : sprintf('%+.3f', $e1) ?></td>
<td class="k <?= ($e0 !== null && $e1 !== null && $e0 > 0 && $e1 > 0) ? 'good' : ($ev < 0 ? 'bad' : 'mid') ?>"><?= ($e0 !== null && $e1 !== null && $e0 > 0 && $e1 > 0) ? 'profitable old AND new' : ($ev < 0 ? 'loses money' : 'mixed') ?></td></tr>
<?php endforeach; ?></table>
<div class="note">Applied to <b>all</b> trades, because you never know in advance which trade will become an MTG1 or a loss. Each step's stake is &times;<?= number_format($wa['mult'], 2) ?> the previous one, so any win in the series nets +<?= $h($payout) ?>. "Loss costs" = what one fully lost series costs, in base stakes.
A deeper ladder wins more series but pays far more when it fails. Only "profitable old AND new" means waiting longer actually helps.</div>
<?php endif; ?>

<h3>5. WAIT one candle - can MTG1 trades become Direct wins?</h3>
<?php if ($policyFilter): ?><div class="note"><b>Filtered:</b> the table below uses only the trades taken by your rule (<code><?= $h($ruleTxt) ?></code>, mode: <?= $h($ruleMode === 'keep' ? 'trade ONLY' : 'SKIP') ?>). Clear the rule box to see all trades.</div><?php endif; ?>
<?php if (!$policies): ?>
<div class="note">This section needs the scanner's candle-after-trigger data. Run the <a href="?view=scan&amp;budget=40&amp;reset=1">entry-path scanner</a> once (the file format changed, so it starts again) and reload this page.</div>
<?php else: ?>
<div class="sub">Idea: instead of betting the first trade candle and using the second as the martingale step, <b>wait</b>, watch what the candles do, and bet only at the better moment as a plain single bet. Each row is an independent single bet (stake 1, payout <?= $h($payout) ?>, break-even <?= $pct($beDirect) ?>); old/new = before/after <?= $h($split) ?>.
The colour flags come from the real candles after the trigger, so these are real outcomes, not estimates.</div>
<table><tr><th>#</th><th class="k">policy</th><th>bets</th><th>wins</th><th>win %</th><th>95% range</th><th>EV / bet</th><th>old win %</th><th>new win %</th><th class="k">verdict</th></tr>
<?php foreach ($policies as $pl): $n = $pl['n']; [$lo, $hi] = wilson($pl['w'], $n); $r = $n ? $pl['w'] / $n : null; $ev = $n ? ($pl['w'] * $payout - ($n - $pl['w'])) / $n : 0;
      $o0 = $pl['pp'][0][1] ? $pl['pp'][0][0] / $pl['pp'][0][1] : null; $o1 = $pl['pp'][1][1] ? $pl['pp'][1][0] / $pl['pp'][1][1] : null; ?>
<tr><td><?= $h($pl['id']) ?></td><td class="k"><?= $h($pl['name']) ?></td><td><?= $n ?></td><td><?= $pl['w'] ?></td><td><b><?= $pct($r) ?></b></td><td><?= $n ? $pct($lo) . ' – ' . $pct($hi) : '—' ?></td>
    <td class="<?= $ev >= 0 ? 'good' : 'bad' ?>"><?= number_format($ev, 3) ?></td><td><?= $pct($o0) ?></td><td><?= $pct($o1) ?></td>
    <td class="k <?= $n < 50 ? 'na' : ($lo > $beDirect ? 'good' : ($hi < $beDirect ? 'bad' : 'mid')) ?>"><?= $n < 50 ? 'too few' : ($lo > $beDirect ? 'edge' : ($hi < $beDirect ? 'below break-even' : 'inconclusive')) ?></td></tr>
<?php endforeach; ?></table>
<div class="note"><b>How to read it:</b> if waiting (B-G) wins noticeably more often than A and its whole range clears <?= $pct($beDirect) ?>, then waiting turns MTG1-type outcomes into profitable single bets. If every row stays near 50%, the candles after the trigger are a coin flip whatever happened before, and no timing trick fixes it.
Row C is the MTG1 leg on its own: its win rate is why martingale does or does not pay. The column "z: 2nd candle wins after 1st failed" in section 1 shows which properties predict it.</div>
<?php endif; ?>

<h3>5b. Market-regime matrix - does the entry (or waiting) work in any regime?</h3>
<?php if (!$regOut): ?><div class="note">No regime data yet. Run the <a href="?view=scan&amp;budget=45&amp;reset=1">entry-path scanner</a> (it now downloads many files in parallel, so it is much faster) and reload.</div>
<?php else: ?>
<div class="sub">Each block splits all trades by one market-state measure and shows, inside every class, the win rate of: <b>A</b> bet candle 1 (your Direct entry), <b>B</b> skip candle 1 and bet candle 2, <b>C</b> bet candle 2 only after candle 1 failed, <b>E</b> bet candle 3 only after two failures. Break-even is <?= $pct($beDirect) ?>. Green = the whole 95% range is above break-even, red = below. With ~13 measures x 3 classes x 4 policies tested, expect a few green cells by luck - a real regime effect shows in A <u>and</u> repeats in a related measure and in both old and new data.</div>
<?php foreach ($regOut as $rg): ?>
<h4><?= $h($rg['title']) ?></h4>
<table><tr><th class="k">regime class</th><th>trades</th><th>A: candle 1</th><th>B: candle 2</th><th>C: candle 2 after 1 failed</th><th>E: candle 3 after 2 failed</th></tr>
<?php foreach ($rg['rows'] as $ci => $r): ?>
<tr><td class="k"><?= $h($rg['names'][$ci]) ?></td><td><?= $r['n'] ?></td>
<?php foreach (['A', 'B', 'C', 'E'] as $pk): [$w, $n] = $r[$pk]; [$lo, $hi] = wilson($w, $n); ?>
<td class="<?= $n < 40 ? 'na' : ($lo > $beDirect ? 'good' : ($hi < $beDirect ? 'bad' : '')) ?>"><?= $n ? '<b>' . $pct($w / $n) . '</b> <small>(' . $n . ')</small>' : '-' ?></td>
<?php endforeach; ?></tr>
<?php endforeach; ?></table>
<?php endforeach; ?>
<?php endif; ?>

<h3>6. Cheat sheet - buckets that behaved the same way in BOTH periods</h3>
<div class="sub">Of all <?= count($usable) ?> properties, only buckets with at least <?= $h($minN) ?> trades (20+ in each period) that are on the same side of the period average in both the old and the new period. Ranked by Direct %. With hundreds of buckets tested, a few look consistent by luck - treat these as ideas to test in the rule tester, not as rules.</div>
<?php foreach ([['Best (prefer these entries)', $cheatBest], ['Worst (avoid these entries)', $cheatWorst]] as [$ttl, $rows]): ?>
<h4><?= $h($ttl) ?></h4>
<table><tr><th class="k">property</th><th class="k">bucket</th><th>trades</th><th>Direct %</th><th>95% range</th><th>old %</th><th>new %</th><th>MTG1 % of wins</th></tr>
<?php foreach ($rows as $c): ?>
<tr><td class="k"><?= $h($featMeta[$c['f']][0]) ?></td><td class="k"><b><?= $h($c['k']) ?></b></td><td><?= $c['n'] ?></td><td><b><?= $pct($c['d']) ?></b></td><td><?= $pct($c['lo']) ?> – <?= $pct($c['hi']) ?></td>
    <td><?= $pct($c['tr']) ?></td><td><?= $pct($c['te']) ?></td><td><?= $pct($c['ms'], 0) ?></td></tr>
<?php endforeach; if (!$rows): ?><tr><td class="k" colspan="8">none</td></tr><?php endif; ?></table>
<?php endforeach; ?>

<h3>7. Outcome mix by year</h3>
<table><tr><th>year</th><th>trades</th><th>Direct %</th><th>MTG1 %</th><th>loss %</th><th>Direct-only EV</th><th>Full EV</th></tr>
<?php foreach ($yearMix as $y => $c): $n = array_sum($c); ?>
<tr><td><?= $h($y) ?></td><td><?= $n ?></td><td class="<?= $c[0] / $n > $beDirect ? 'good' : 'bad' ?>"><?= $pct($c[0] / $n) ?></td><td><?= $pct($c[1] / $n) ?></td><td><?= $pct($c[2] / $n) ?></td>
    <td><?= number_format($evDirect($c[0], $c[1], $c[2]), 3) ?></td><td><?= number_format($evFull($c[0], $c[1], $c[2]), 3) ?></td></tr>
<?php endforeach; ?></table>

<h3>How to use this to cut the MTG1 dependency</h3>
<div class="note">
1. Part 2 tells you in plain numbers how a Direct trade differs from an MTG1 trade (wick sizes, body sizes, retracement...). Properties with |t| &ge; 3 are real differences.<br>
2. Part 1 / 4: properties with z &ge; 3 and buckets that are "stable" in both periods are the only ones worth filtering on.<br>
3. Turn an idea into a rule in part A (e.g. <code>wtf4&lt;0.15; vol&gt;=1.0</code>) and judge it on the TEST row and the year table - not on the train row.<br>
4. Part 3 finds skip-rules automatically (including two-property combinations) and tests them on newer data.<br>
5. Re-run after each backfill chunk: a rule that keeps holding on more unseen data is trustworthy; one that flips is noise.
</div>
</body></html>

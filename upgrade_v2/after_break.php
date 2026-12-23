<?php
// =============================================================================
// UPGRADE V2 - AFTER-BREAK CANDLE PROBE      (READ-ONLY: writes nothing to the database)
//
// Idea being tested: the strategy breaks the level with a streak of >= 3 candles of one colour, then bets on the
// reversal (trade candle = Direct, next = MTG1). In some LOSSES the market keeps consolidating and a LATER candle
// (e.g. the 7th) finally goes the winning way. Does that happen more often when the LEFT-SIDE trend (before the
// setup) is weak / the market was consolidating?
//
//   upgrade_v2/after_break.php                              summary tables
//   upgrade_v2/after_break.php?pos=7&base=streak&set=L      7th candle counted from the FIRST streak candle, losses only
//   upgrade_v2/after_break.php?view=chart&pair=GBPAUD&t=2016-01-08 17:00:00     one trade drawn with numbered candles
//
// Candle numbering:   base=streak : 1,2,3 = the streak candles (when the streak has exactly 3), 4 = trade candle (Direct),
//                                   5 = MTG1 candle, 6, 7 ... = later candles.      (default - "all old rules + 3 candles")
//                     base=trade  : 1 = trade candle (Direct), 2 = MTG1 candle, 3, 4 ... 7 ...
//
// Data: entry_context.csv written by mtg_lab.php?view=scan (needs the nx1..nx8 columns). Nothing else is required.
// Charts: day files are read from GitHub (same source as the backfill) / local dir for the current month.
//
// Honest-testing notes printed on the page:
//   * set=L (only losses) is allowed here because after the trade candle AND the MTG1 candle have both lost you KNOW it
//     is a loss; a bet on a later candle is a real "recovery" bet. But the filters must use only things known BEFORE
//     the entry (left-side trend, consolidation) - the filter box only offers those.
//   * Many buckets are tested, so the table shows a Benjamini-Hochberg q-value and an old-vs-new stability check.
// =============================================================================
ini_set('display_errors', 1);
error_reporting(E_ALL);
set_time_limit(180);
ini_set('memory_limit', '768M');

$h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$view = ($_GET['view'] ?? '') === 'chart' ? 'chart' : 'sum';

// ----------------------------------------------------------------- small statistics helpers
function ab_wilson(int $w, int $n, float $z = 1.96): array
{
    if ($n <= 0) return [0.0, 0.0];
    $p = $w / $n; $den = 1 + $z * $z / $n; $ctr = $p + $z * $z / (2 * $n);
    $mar = $z * sqrt(($p * (1 - $p) + $z * $z / (4 * $n)) / $n);
    return [max(0.0, ($ctr - $mar) / $den), min(1.0, ($ctr + $mar) / $den)];
}
function ab_phi(float $z): float            // standard normal CDF (Abramowitz-Stegun 7.1.26)
{
    $x = abs($z) / M_SQRT2; $t = 1 / (1 + 0.3275911 * $x);
    $y = 1 - (((((1.061405429 * $t - 1.453152027) * $t) + 1.421413741) * $t - 0.284496736) * $t + 0.254829592) * $t * exp(-$x * $x);
    return $z >= 0 ? 0.5 * (1 + $y) : 0.5 * (1 - $y);
}
function ab_pgt(int $w, int $n, float $p0): float   // one-sided p: is the true rate > p0 ?
{
    if ($n <= 0) return 1.0;
    $z = ($w / $n - $p0) / sqrt($p0 * (1 - $p0) / $n);
    return 1 - ab_phi($z);
}

// ----------------------------------------------------------------- chart view (one trade)
if ($view === 'chart'):
    $cfg = require __DIR__ . '/config.php';
    require_once __DIR__ . '/source.php';
    require_once __DIR__ . '/engine.php';
    $pair = preg_replace('/[^A-Z]/', '', strtoupper((string)($_GET['pair'] ?? '')));
    $tStr = (string)($_GET['t'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $tStr) || $pair === '') die('need pair=EURUSD&t=YYYY-MM-DD HH:MM:SS');
    echo ab_chart_page($cfg, $pair, $tStr, $h);
    exit;
endif;

// =============================================================================
// the chart renderer lives in a function so it can also be used inline on the summary page
// =============================================================================
function ab_news_for(string $date): array
{
    static $conn = null;
    if ($conn === null) { try { require_once dirname(__DIR__) . '/db.php'; $conn = $GLOBALS['conn'] ?? false; } catch (Throwable $e) { $conn = false; } }
    if (!$conn) return [];
    $ist = new DateTimeZone('Asia/Kolkata'); $out = [];
    $st = $conn->prepare("SELECT impact, event_date, event_time FROM economic_events WHERE event_date = ?");
    if (!$st) return [];
    $st->bind_param('s', $date); $st->execute(); $st->bind_result($impact, $evDate, $evTime);
    while ($st->fetch()) {
        $raw = trim((string)$evTime); $str = (strlen($raw) <= 8) ? $evDate . ' ' . $raw : $raw;
        try { $out[] = ['impact' => (int)$impact, 'time' => (new DateTime($str, $ist))->getTimestamp()]; } catch (Exception $e) {}
    }
    $st->close();
    return $out;
}

// returns inline SVG (or an error string wrapped in a div) for one trade, candles numbered after the break
function ab_chart_svg(array $cfg, string $pair, string $tStr, int $showPos = 7, string $base = 'streak'): string
{
    require_once __DIR__ . '/source.php';
    require_once __DIR__ . '/engine.php';
    $ist = new DateTimeZone('Asia/Kolkata');
    $date = substr($tStr, 0, 10);
    try { $f = acquire_day_file($cfg, $pair, $date); } catch (Throwable $e) { return '<div class="err">Download failed: ' . htmlspecialchars($e->getMessage()) . '</div>'; }
    if (!$f) return '<div class="err">No candle file for ' . htmlspecialchars("$pair $date") . '</div>';
    $candles = read_day_candles($f['path'], $date); release_day_file($f);
    $alertTs = (new DateTime($tStr, $ist))->getTimestamp();
    $r = scan_day($cfg, $pair, $date, $candles, ab_news_for($date), true);
    $sg = null; foreach ($r['signals'] as $s) if ($s['alert_time'] === $alertTs) { $sg = $s; break; }
    if (!$sg || !isset($sg['eval']['time'])) return '<div class="err">Signal not reproduced from the file (no win/loss at that time).</div>';

    $idx = []; foreach ($candles as $k => $c) $idx[$c['time']] = $k;
    $ev = $sg['eval']; $ai = $idx[$alertTs]; $evIdx = $idx[$ev['time']];
    $isDirect = $ev['result'] === 'win' && $ev['reason'] === 'Direct Win';
    $tradeIdx = $isDirect ? $evIdx : $evIdx - 1; $ti = $tradeIdx - 1;
    $isUp = $sg['direction'] === 'UP'; $bs = $isUp ? 1 : -1;
    $isStreak = fn(array $c) => $isUp ? $c['close'] < $c['open'] : $c['close'] > $c['open'];
    $len = 0; for ($j = $ti; $j >= 0 && $isStreak($candles[$j]); $j--) $len++;
    $streakStart = $ti - $len + 1;
    $winCol = fn(array $c) => $isUp ? $c['close'] > $c['open'] : $c['close'] < $c['open'];

    $from = max(0, $ai - 7); $to = min(count($candles) - 1, $tradeIdx + 9);
    $o3 = $sg['ohlc'][2]; $mid = ($o3['H'] + $o3['L']) / 2; $target = $sg['target'];
    $view = array_slice($candles, $from, $to - $from + 1, true);
    $hi = max(array_map(fn($c) => $c['high'], $view)); $lo = min(array_map(fn($c) => $c['low'], $view));
    $hi = max($hi, $target, $mid); $lo = min($lo, $target, $mid);
    $pad = ($hi - $lo) * 0.08 ?: 0.0001; $hi += $pad; $lo -= $pad;

    $W = 980; $H = 400; $L = 60; $R = 70; $T = 16; $B = 74;
    $n = count($view); $step = ($W - $L - $R) / max($n, 1); $bw = max(4, $step * 0.6);
    $x = fn($p) => $L + $p * $step + $step / 2;
    $y = fn($pr) => $T + ($hi - $pr) / ($hi - $lo) * ($H - $T - $B);
    $dec = $target < 10 ? 5 : 3;

    $o = "<svg viewBox=\"0 0 $W $H\" width=\"100%\" style=\"background:#fff;border:1px solid #ddd\" font-family=\"Arial\" font-size=\"11\">";
    for ($g = 0; $g <= 4; $g++) {
        $p = $lo + ($hi - $lo) * $g / 4; $yy = $y($p);
        $o .= "<line x1=\"$L\" x2=\"" . ($W - $R) . "\" y1=\"$yy\" y2=\"$yy\" stroke=\"#eee\"/><text x=\"" . ($L - 4) . "\" y=\"" . ($yy + 4) . "\" text-anchor=\"end\" fill=\"#666\">" . number_format($p, $dec) . "</text>";
    }
    $lvls = [[$y($target), '#1565c0', '', 'target'], [$y($mid), '#8e24aa', '4,3', 'C3 50%']];
    usort($lvls, fn($a, $b) => $a[0] <=> $b[0]);
    $prevLy = -INF;
    foreach ($lvls as [$yy, $col, $dash, $lab]) {
        $ly = max($yy, $prevLy + 14); $prevLy = $ly;                // labels never overlap
        $o .= "<line x1=\"$L\" x2=\"" . ($W - $R) . "\" y1=\"$yy\" y2=\"$yy\" stroke=\"$col\" stroke-width=\"1.4\" stroke-dasharray=\"$dash\"/><text x=\"" . ($W - $R + 4) . "\" y=\"" . ($ly + 4) . "\" fill=\"$col\" font-weight=\"bold\">$lab</text>";
    }
    $p = 0;
    foreach ($view as $i => $c) {
        $xx = $x($p); $up = $c['close'] >= $c['open'];
        $col = abs($c['close'] - $c['open']) < 1e-9 ? '#888' : ($up ? '#0a9a7b' : '#e5384a');
        $top = $y(max($c['open'], $c['close'])); $bot = $y(min($c['open'], $c['close']));
        $o .= "<line x1=\"$xx\" x2=\"$xx\" y1=\"" . $y($c['high']) . "\" y2=\"" . $y($c['low']) . "\" stroke=\"$col\"/><rect x=\"" . ($xx - $bw / 2) . "\" y=\"$top\" width=\"$bw\" height=\"" . max(1, $bot - $top) . "\" fill=\"$col\"/>";

        // label rows under the plot: row 0 = setup (C1..C5), row 1 = streak S / trade candle number, row 2 = time
        $k = $i - ($ai - 4);
        if ($k >= 0 && $k <= 4) $o .= "<text x=\"$xx\" y=\"" . ($H - $B + 14) . "\" text-anchor=\"middle\" fill=\"#444\" font-weight=\"bold\">C" . ($k + 1) . "</text>";
        if ($i >= $streakStart) {
            $numStreak = $i - $streakStart + 1;                    // 1,2,3 = streak, 4 = trade candle ...
            $numTrade  = $i - $tradeIdx + 1;                       // <=0 streak, 1 = trade candle ...
            $num = $base === 'trade' ? $numTrade : $numStreak;
            if ($base === 'trade' && $numTrade <= 0) $num = 0;
            if ($num > 0 || $i <= $ti) {
                $isShow = $num === $showPos; $lab = $i <= $ti ? 'S' . $numStreak : '#' . $num;
                $o .= "<text x=\"$xx\" y=\"" . ($H - $B + 30) . "\" text-anchor=\"middle\" fill=\"" . ($isShow ? '#e65100' : '#1565c0') . "\" font-weight=\"bold\">$lab</text>";
            }
            if ($i > $ti) {                                        // would a bet on this candle have won?
                $w = $winCol($c); $cx = $x($p);
                $o .= "<text x=\"$cx\" y=\"" . ($H - $B + 45) . "\" text-anchor=\"middle\" fill=\"" . ($w ? '#2e7d32' : '#c62828') . "\" font-weight=\"bold\">" . ($w ? 'WIN' : 'lose') . "</text>";
                if (($base === 'streak' && $i - $streakStart + 1 === $showPos) || ($base === 'trade' && $i - $tradeIdx + 1 === $showPos))
                    $o .= "<rect x=\"" . ($xx - $step / 2) . "\" y=\"$T\" width=\"$step\" height=\"" . ($H - $T - $B) . "\" fill=\"#ff9800\" opacity=\"0.15\"/>";
            }
        }
        if ($i === $ai) $o .= "<polygon points=\"" . ($xx - 5) . "," . ($T + 2) . " " . ($xx + 5) . "," . ($T + 2) . " $xx," . ($T + 11) . "\" fill=\"#f9a825\"/>";
        if ($p % 3 === 0) $o .= "<text x=\"$xx\" y=\"" . ($H - 6) . "\" text-anchor=\"middle\" fill=\"#666\">" . (new DateTime('@' . $c['time']))->setTimezone($ist)->format('H:i') . "</text>";
        $p++;
    }
    return $o . '</svg>';
}

function ab_chart_page(array $cfg, string $pair, string $tStr, callable $h): string
{
    $pos = max(1, min(14, (int)($_GET['pos'] ?? 7)));
    $base = ($_GET['base'] ?? 'streak') === 'trade' ? 'trade' : 'streak';
    $svg = ab_chart_svg($cfg, $pair, $tStr, $pos, $base);
    return '<!doctype html><meta charset="utf-8"><title>' . $h("$pair $tStr") . '</title><body style="font-family:Arial;margin:16px;max-width:1040px">'
        . '<h3>' . $h($pair) . ' &nbsp; signal ' . $h($tStr) . ' IST</h3>' . $svg
        . '<p style="color:#555;font-size:13px">Labels under the chart: C1-C5 = setup candles, S1.. = breakout streak, #n = candle number counted '
        . ($base === 'trade' ? 'from the trade candle (#1 = Direct, #2 = MTG1)' : 'from the first streak candle (#4 = Direct, #5 = MTG1 when the streak has 3 candles)')
        . '. WIN / lose = would a flat bet on that candle in the reversal direction have won. Orange band = candle #' . $pos . '.</p>'
        . '<p><a href="javascript:history.back()">&larr; back</a></p>';
}

// =============================================================================
// summary view
// =============================================================================
$pos    = max(1, min(14, (int)($_GET['pos'] ?? 7)));
$base   = ($_GET['base'] ?? 'streak') === 'trade' ? 'trade' : 'streak';
$set    = in_array($_GET['set'] ?? 'L', ['L', 'M', 'D', 'ML', 'all'], true) ? ($_GET['set'] ?? 'L') : 'L';
$payout = max(0.1, min(2.0, (float)($_GET['payout'] ?? 0.85)));
$be     = 1 / (1 + $payout);
$minN   = max(10, min(2000, (int)($_GET['min_n'] ?? 40)));
$listMode = in_array($_GET['list'] ?? 'win', ['win', 'lose', 'all'], true) ? ($_GET['list'] ?? 'win') : 'win';
$listN  = max(5, min(200, (int)($_GET['show'] ?? 30)));
$inline = max(0, min(12, (int)($_GET['inline'] ?? 0)));
$filterTxt = trim((string)($_GET['f'] ?? ''));

$ctxFile = __DIR__ . '/entry_context.csv';
if (!is_file($ctxFile)) die('<p style="font-family:Arial">entry_context.csv not found. Run <code>mtg_lab.php?view=scan&amp;budget=30&amp;reset=1</code> first.</p>');
$fh = fopen($ctxFile, 'r'); $hdr = fgetcsv($fh, 0, ',', '"', '');
$need = ['nx1', 'nx2', 'nx3', 'nx4', 'nx5', 'nx6', 'nx7', 'nx8', 'st_len'];
foreach ($need as $nc) if (!in_array($nc, $hdr, true)) die('<p style="font-family:Arial">entry_context.csv has no ' . $h($nc) . ' column - re-run the scan with reset=1.</p>');
$colIdx = array_flip($hdr);
$featNames = [];                       // numeric pre-entry features (everything except identifiers and the outcome flags)
foreach (array_slice($hdr, 3) as $cn) if (strpos($cn, 'nx') !== 0) $featNames[] = $cn;

$labels = [
    'pre_er24' => 'LEFT trend: efficiency ratio of the 24 candles before the setup (1 = straight trend, 0 = chop)',
    'er48' => 'LEFT trend: efficiency ratio, 48 candles', 'er96' => 'LEFT trend: efficiency ratio, 96 candles',
    'pre_w12' => 'LEFT range width, 12 candles (in setup ranges - small = consolidation)', 'pre_w24' => 'LEFT range width, 24 candles', 'pre_w48' => 'LEFT range width, 48 candles',
    'pre_flips24' => 'LEFT colour flips (share of candles changing colour - high = choppy)', 'pre_comp' => 'LEFT volatility squeeze (<1 = squeezing)',
    'pre_brk3' => 'C3 closed beyond the prior 24-candle range (>0 = breakout)', 'pre_pos24' => 'position of C3 in the prior 24-candle range',
    'sd20' => 'LEFT std-dev of last 20 closes', 'ma50_dist' => 'distance to 50-SMA (with the bet)', 'ma20_slope' => 'slope of 20-SMA (with the bet)',
    'adx14' => 'ADX(14) trend strength', 'htf_dir3' => 'last 3 hours direction (+3 = all with your bet)', 'chop14' => 'Choppiness index (100 = range-bound)',
    'vr4' => 'variance ratio 4 (<1 mean-reverting)', 'vr8' => 'variance ratio 8', 'atr_pct' => 'ATR percentile', 'rv_ratio' => 'volatility ratio (<1 calming)',
    'ret1h' => 'return last hour (with the bet)', 'ret5h' => 'return last 5 hours (with the bet)', 'range_touch48' => 'how often the 48-candle range edges were tested',
    'st_len' => 'BREAKOUT: streak length', 'st_span' => 'BREAKOUT: candles from alert to the last streak candle', 'st_move' => 'BREAKOUT: streak move (setup ranges)',
    'st_lastbody' => 'BREAKOUT: last streak body', 'st_meanbody' => 'BREAKOUT: mean streak body', 'st_range_last' => 'BREAKOUT: last streak candle range',
    'st_beyond' => 'BREAKOUT: how far beyond the target the streak closed', 'day_pos' => 'position in the day range', 'day_ext' => 'extension from the day extreme',
    'bb_width' => 'Bollinger width', 'rsi14' => 'RSI(14) (0 = most exhausted)', 'ema50_dist' => 'distance to 50-EMA', 'ema100_dist' => 'distance to 100-EMA',
];

// ---- parse filter text:  name op value [, ...]   ops: <= >= < > = !=      e.g.  pre_er24<=0.35, st_len=3, pair=GBPAUD
$conds = []; $filterErr = [];
if ($filterTxt !== '') foreach (preg_split('/[,;]+/', $filterTxt) as $part) {
    $part = trim($part); if ($part === '') continue;
    if (!preg_match('/^([a-z0-9_]+)\s*(<=|>=|!=|<|>|=)\s*([A-Za-z0-9_.\-]+)$/', $part, $m)) { $filterErr[] = $part; continue; }
    if ($m[1] === 'pair') { $conds[] = ['pair', $m[2], strtoupper($m[3])]; continue; }
    if (!in_array($m[1], $featNames, true)) { $filterErr[] = $part . ' (unknown property)'; continue; }
    $conds[] = [$m[1], $m[2], (float)$m[3]];
}

// ---- read rows
$rows = []; $nFile = 0;
$fi = []; foreach ($featNames as $fn) $fi[$fn] = $colIdx[$fn];
while (($d = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    if (count($d) !== count($hdr)) continue;
    $nFile++;
    $cls = $d[2];
    if ($set === 'L' && $cls !== 'L') continue;
    if ($set === 'M' && $cls !== 'M') continue;
    if ($set === 'D' && $cls !== 'D') continue;
    if ($set === 'ML' && $cls === 'D') continue;
    $f = []; foreach ($fi as $fn => $ix) $f[$fn] = (float)$d[$ix];
    $nx = []; for ($k = 1; $k <= 8; $k++) $nx[$k] = (int)$d[$colIdx["nx$k"]];
    $rows[] = ['pair' => $d[0], 't' => $d[1], 'cls' => $cls, 'f' => $f, 'nx' => $nx];
}
fclose($fh);
usort($rows, fn($a, $b) => strcmp($a['t'], $b['t']));

$passes = function (array $r) use ($conds): bool {
    foreach ($conds as [$n, $op, $v]) {
        $x = $n === 'pair' ? $r['pair'] : $r['f'][$n];
        switch ($op) {
            case '<=': if (!($x <= $v)) return false; break;
            case '>=': if (!($x >= $v)) return false; break;
            case '<':  if (!($x <  $v)) return false; break;
            case '>':  if (!($x >  $v)) return false; break;
            case '=':  if ($n === 'pair' ? $x !== $v : abs($x - $v) > 1e-9) return false; break;
            case '!=': if ($n === 'pair' ? $x === $v : abs($x - $v) <= 1e-9) return false; break;
        }
    }
    return true;
};
// which candle index (1..8, counted from the trade candle) is "candle $pos" for this row; null = out of data range
$kOf = function (array $r) use ($pos, $base): ?int {
    $k = $base === 'trade' ? $pos : $pos - (int)$r['f']['st_len'];
    return ($k >= 1 && $k <= 8) ? $k : null;
};
// outcome fixed by the subset itself (not a finding): L -> candles 1,2 lost; M -> 1 lost, 2 won; D -> 1 won
$fixed = function (string $cls, int $k) use ($set): bool {
    if ($set === 'all') return false;
    return ($cls === 'L' && $k <= 2) || ($cls === 'M' && $k <= 2) || ($cls === 'D' && $k === 1);
};
$splitT = $rows ? $rows[(int)(count($rows) / 2)]['t'] : '';

$sel = array_values(array_filter($rows, $passes));
$evOf = fn(float $p) => $p * $payout - (1 - $p);

// ---- position table (always counted from the trade candle, k = 1..8, on the filtered rows)
$posTab = [];
for ($k = 1; $k <= 8; $k++) {
    $n = 0; $w = 0; $n1 = $w1 = $n2 = $w2 = 0; $fx = 0;
    foreach ($sel as $r) {
        if ($fixed($r['cls'], $k)) { $fx++; continue; }
        if ($r['nx'][$k] < 0) continue;
        $n++; $w += $r['nx'][$k];
        if ($r['t'] < $splitT) { $n1++; $w1 += $r['nx'][$k]; } else { $n2++; $w2 += $r['nx'][$k]; }
    }
    $posTab[$k] = compact('n', 'w', 'n1', 'w1', 'n2', 'w2', 'fx');
}

// ---- the chosen candle on the filtered rows
$cn = 0; $cw = 0; $cn1 = $cw1 = $cn2 = $cw2 = 0; $byYear = [];
foreach ($sel as $r) {
    $k = $kOf($r); if ($k === null || $fixed($r['cls'], $k) || $r['nx'][$k] < 0) continue;
    $v = $r['nx'][$k]; $cn++; $cw += $v; $yr = substr($r['t'], 0, 4);
    $byYear[$yr] = $byYear[$yr] ?? [0, 0]; $byYear[$yr][0]++; $byYear[$yr][1] += $v;
    if ($r['t'] < $splitT) { $cn1++; $cw1 += $v; } else { $cn2++; $cw2 += $v; }
}
ksort($byYear);

// ---- bucket scan over the pre-entry properties (terciles cut on ALL rows of the chosen set, filter applied on top)
$scan = [];
if (!$filterErr) {
    foreach ($featNames as $fn) {
        if ($fn === 'st_len') continue;
        $vals = []; foreach ($rows as $r) $vals[] = $r['f'][$fn];
        sort($vals); $nv = count($vals); if ($nv < 60) continue;
        $q1 = $vals[(int)($nv / 3)]; $q2 = $vals[(int)(2 * $nv / 3)];
        if ($q1 == $q2) continue;
        $bk = [[null, $q1, 'low'], [$q1, $q2, 'mid'], [$q2, null, 'high']];
        foreach ($bk as [$lo, $hi, $nm]) {
            $n = 0; $w = 0; $n1 = $w1 = $n2 = $w2 = 0;
            foreach ($sel as $r) {
                $x = $r['f'][$fn];
                if ($lo !== null && $x < $lo) continue; if ($hi !== null && $x >= $hi) continue;
                if ($lo === null && $hi !== null && !($x < $hi)) continue;
                $k = $kOf($r); if ($k === null || $fixed($r['cls'], $k) || $r['nx'][$k] < 0) continue;
                $v = $r['nx'][$k]; $n++; $w += $v;
                if ($r['t'] < $splitT) { $n1++; $w1 += $v; } else { $n2++; $w2 += $v; }
            }
            if ($n < $minN) continue;
            $range = ($lo === null ? '< ' . round($hi, 3) : ($hi === null ? '>= ' . round($lo, 3) : round($lo, 3) . ' .. ' . round($hi, 3)));
            $scan[] = ['f' => $fn, 'nm' => $nm, 'range' => $range, 'lo' => $lo, 'hi' => $hi, 'n' => $n, 'w' => $w, 'p' => $w / $n, 'pv' => ab_pgt($w, $n, $be),
                       'r1' => $n1 ? $w1 / $n1 : null, 'r2' => $n2 ? $w2 / $n2 : null, 'n1' => $n1, 'n2' => $n2];
        }
    }
    usort($scan, fn($a, $b) => $a['pv'] <=> $b['pv']);
    $m = count($scan); $prevQ = 1.0;
    for ($i = $m - 1; $i >= 0; $i--) { $q = min($prevQ, $scan[$i]['pv'] * $m / ($i + 1)); $scan[$i]['q'] = $q; $prevQ = $q; }
}

// ---- example trades for the chart list
$examples = [];
foreach ($sel as $r) {
    $k = $kOf($r); if ($k === null || $fixed($r['cls'], $k) || $r['nx'][$k] < 0) continue;
    if ($listMode === 'win' && $r['nx'][$k] !== 1) continue;
    if ($listMode === 'lose' && $r['nx'][$k] !== 0) continue;
    $examples[] = $r;
}
$examples = array_slice(array_reverse($examples), 0, $listN);        // newest first

$presets = [
    'weak left trend (efficiency ratio low)'            => 'pre_er24<=0.30',
    'weak left trend, 48 candles'                       => 'er48<=0.15',
    'consolidating before the setup (narrow range)'     => 'pre_w24<=2.5',
    'choppy before the setup (many colour flips)'       => 'pre_flips24>=0.55',
    'range-bound market (choppiness high)'              => 'chop14>=55',
    'squeeze: volatility shrinking'                     => 'pre_comp<=0.8',
    'streak of exactly 3'                               => 'st_len=3',
    'weak left trend + streak of exactly 3'             => 'pre_er24<=0.30, st_len=3',
    'weak trend + consolidation + 3-streak'             => 'pre_er24<=0.30, pre_w24<=3, st_len=3',
    'strong left trend (for comparison)'                => 'pre_er24>=0.55',
];
$qs = function (array $over) {
    $p = array_merge($_GET, $over); unset($p['view']);
    return '?' . http_build_query($p);
};
$fmtp = fn(?float $v) => $v === null ? '-' : number_format(100 * $v, 1) . '%';
?>
<!doctype html>
<html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Does a later candle win?</title>
<style>
 body{font-family:Arial,Helvetica,sans-serif;margin:16px;max-width:900px;color:#222;font-size:16px}
 h2{margin:4px 0 12px} h3{margin:26px 0 8px}
 form{background:#f4f6f8;border:1px solid #dde;padding:12px;border-radius:8px}
 label{display:block;margin:8px 0 2px;font-weight:bold;font-size:14px} select,input{font-size:15px;padding:4px}
 .verdict{border-radius:10px;padding:16px;margin:16px 0;font-size:18px}
 .no{background:#fdecea;border:2px solid #e57373} .maybe{background:#fff8e1;border:2px solid #ffca28} .yes{background:#e8f5e9;border:2px solid #66bb6a}
 .big{display:flex;gap:12px;flex-wrap:wrap;margin-top:10px} .box{background:#fff;border:1px solid #ccc;border-radius:8px;padding:10px 14px;min-width:150px}
 .box b{display:block;font-size:26px} .box span{font-size:13px;color:#555}
 table{border-collapse:collapse;font-size:15px;margin:6px 0} th,td{border:1px solid #ddd;padding:5px 10px;text-align:left} th{background:#f3f3f3}
 .g{background:#e3f6e3} .r{background:#fbe5e5} .muted{color:#666;font-size:13px} a{color:#1565c0}
 details{margin-top:24px} summary{cursor:pointer;color:#555}
</style></head><body>
<h2>Does a later candle win after a loss?</h2>
<p class="muted">Read-only page - it changes nothing in your database.</p>

<form method="get" id="f">
 <label>Which candle to bet on?</label>
 <select name="pos" onchange="this.form.submit()">
 <?php for ($i = 4; $i <= 11; $i++): ?><option value="<?= $i ?>"<?= $pos === $i ? ' selected' : '' ?>>candle <?= $i ?><?= $i === 4 ? ' (the normal first trade)' : ($i === 5 ? ' (MTG1)' : ($i === 6 ? ' (right after MTG1 loses)' : '')) ?></option><?php endfor; ?>
 </select>
 <div class="muted">Counting: the 3 breakout candles are 1, 2, 3. Then 4 = first trade, 5 = MTG1, 6, 7, 8 ...</div>

 <label>Which trades?</label>
 <select name="set" onchange="this.form.submit()">
  <option value="L"<?= $set === 'L' ? ' selected' : '' ?>>Only trades that LOST (bet again after the loss)</option>
  <option value="all"<?= $set === 'all' ? ' selected' : '' ?>>All trades</option>
 </select>

 <label>What was the market like BEFORE the setup?</label>
 <select name="f" onchange="this.form.submit()">
  <option value="">Any market</option>
  <?php foreach ($presets as $lab => $ft): ?><option value="<?= $h($ft) ?>"<?= $filterTxt === $ft ? ' selected' : '' ?>><?= $h($lab) ?></option><?php endforeach; ?>
  <?php if ($filterTxt !== '' && !in_array($filterTxt, array_values($presets), true)): ?><option value="<?= $h($filterTxt) ?>" selected>custom: <?= $h($filterTxt) ?></option><?php endif; ?>
 </select>

 <label>Payout of your broker (0.85 = you win 85 for every 100 bet)</label>
 <input type="text" name="payout" value="<?= $h($payout) ?>" size="5"> <button>Update</button>
 <input type="hidden" name="base" value="streak"><input type="hidden" name="min_n" value="<?= $minN ?>">
</form>
<?php if ($filterErr): ?><p style="color:#b00020">Could not read the filter: <?= $h(implode(' | ', $filterErr)) ?></p><?php endif; ?>

<?php
$stable = false; $cls = 'maybe'; $msg = '';
if ($cn < 30) { $cls = 'maybe'; $msg = 'Too few trades (' . $cn . ') to say anything. Choose a broader market condition.'; }
else {
    $rate = $cw / $cn; $pv = ab_pgt($cw, $cn, $be);
    $bothHalves = $cn1 >= 15 && $cn2 >= 15 && $cw1 / $cn1 >= $be && $cw2 / $cn2 >= $be;
    if ($rate >= $be && $pv < 0.05 && $bothHalves) { $cls = 'yes'; $msg = 'This looks <b>promising</b>: it wins more than it needs, in both the old and the new years. Still test it live with small money first.'; }
    elseif ($rate >= $be) { $cls = 'maybe'; $msg = 'It is above the needed rate, but <b>not reliable</b> (too few trades, or it is not true in both old and new years).'; }
    else { $cls = 'no'; $msg = '<b>NO - this does not make money.</b> It wins ' . $fmtp($rate) . ' of the time but needs ' . $fmtp($be) . '.'; }
}
?>
<div class="verdict <?= $cls ?>">
 <div>Betting on <b>candle <?= $pos ?></b> <?= $set === 'L' ? 'after a loss' : 'in every trade' ?>, <?= $filterTxt === '' ? 'in any market' : 'in the market you chose' ?>:</div>
 <div style="margin-top:6px"><?= $msg ?></div>
 <?php if ($cn >= 1): $rate = $cw / $cn; ?>
 <div class="big">
  <div class="box"><b><?= $fmtp($rate) ?></b><span>how often candle <?= $pos ?> wins<br>(<?= $cw ?> of <?= $cn ?> trades)</span></div>
  <div class="box"><b><?= $fmtp($be) ?></b><span>needed to break even</span></div>
  <div class="box"><b style="color:<?= $evOf($rate) >= 0 ? '#2e7d32' : '#c62828' ?>"><?= sprintf('%+.1f', 100 * $evOf($rate)) ?></b><span>average result per 100 units bet<br>(before the loss you already took)</span></div>
 </div>
 <?php endif; ?>
</div>

<h3>Does the same hold on every candle?</h3>
<p class="muted">Win rate of each candle after the first trade, same trades as above (assuming a 3-candle breakout). Green = reaches break-even. A coin flip is about 50%.</p>
<table><tr><th>candle</th><th>wins</th><th>win rate</th></tr>
<?php for ($k = 1; $k <= 8; $k++): $t = $posTab[$k]; if ($t['n'] === 0) continue; $pp = $t['w'] / $t['n']; ?>
<tr class="<?= $pp >= $be ? 'g' : '' ?>"><td><?= $k + 3 ?><?= $k === 1 ? ' (first trade)' : ($k === 2 ? ' (MTG1)' : '') ?></td><td><?= $t['w'] ?> of <?= $t['n'] ?></td><td><b><?= $fmtp($pp) ?></b></td></tr>
<?php endfor; ?></table>

<h3>Look at real examples</h3>
<p class="muted">Charts where candle <?= $pos ?> won. Each chart shows C1-C5, the breakout candles S1-S3, then the numbered candles with WIN / lose under them. <b>Remember:</b> about half of all candles win, so a few nice-looking charts are normal and prove nothing - the percentage above is the real answer.</p>
<?php if (!$examples): ?><p>No examples.</p><?php else: ?>
<table><tr><th>date / time (IST)</th><th>pair</th><th>result of candle <?= $pos ?></th><th></th></tr>
<?php foreach (array_slice($examples, 0, 12) as $r): $k = $kOf($r); ?>
<tr><td><?= $h($r['t']) ?></td><td><?= $h($r['pair']) ?></td><td><?= $r['nx'][$k] === 1 ? 'WIN' : 'lose' ?></td>
<td><a target="_blank" href="after_break.php?view=chart&amp;pair=<?= urlencode($r['pair']) ?>&amp;t=<?= urlencode($r['t']) ?>&amp;pos=<?= $pos ?>&amp;base=streak">open chart</a></td></tr>
<?php endforeach; ?></table>
<p><a href="<?= $h($qs(['inline' => 4])) ?>">Show the first 4 charts on this page</a> &nbsp; <a href="<?= $h($qs(['list' => 'lose'])) ?>">show losing examples instead</a></p>
<?php if ($inline): $cfg = require __DIR__ . '/config.php';
   foreach (array_slice($examples, 0, $inline) as $r) { echo '<h4>' . $h($r['pair'] . ' ' . $r['t']) . '</h4>' . ab_chart_svg($cfg, $r['pair'], $r['t'], $pos, 'streak'); flush(); }
endif; endif; ?>

<details><summary><b>Advanced numbers</b> (you can ignore this)</summary>
<p class="muted">Trades in file: <?= $nFile ?>; in the chosen set: <?= count($rows) ?>; after the market filter: <?= count($sel) ?>. Old / new years split at <?= $h(substr($splitT, 0, 10)) ?>.</p>
<?php if ($cn): ?>
<table><tr><th>part</th><th>trades</th><th>win rate</th></tr>
<tr><td>old years</td><td><?= $cn1 ?></td><td><?= $fmtp($cn1 ? $cw1 / $cn1 : null) ?></td></tr>
<tr><td>new years</td><td><?= $cn2 ?></td><td><?= $fmtp($cn2 ? $cw2 / $cn2 : null) ?></td></tr></table>
<table><tr><th>year</th><?php foreach ($byYear as $yr => $_): ?><th><?= $yr ?></th><?php endforeach; ?></tr>
<tr><td>win rate</td><?php foreach ($byYear as $v): ?><td><?= $fmtp($v[1] / $v[0]) ?></td><?php endforeach; ?></tr></table>
<?php endif; ?>
<p class="muted">Which market properties do best for candle <?= $pos ?> (<?= count($scan) ?> tested, so some look good only by luck). "q" must be under 0.10 and both old and new above break-even to count.</p>
<?php if ($scan): ?><table><tr><th>property</th><th>range</th><th>trades</th><th>win rate</th><th>q</th><th>old</th><th>new</th></tr>
<?php foreach (array_slice($scan, 0, 10) as $s): ?><tr><td title="<?= $h($labels[$s['f']] ?? '') ?>"><?= $h($s['f']) ?></td><td><?= $h($s['range']) ?></td><td><?= $s['n'] ?></td><td><?= $fmtp($s['p']) ?></td><td><?= sprintf('%.2f', $s['q']) ?></td><td><?= $fmtp($s['r1']) ?></td><td><?= $fmtp($s['r2']) ?></td></tr><?php endforeach; ?></table><?php endif; ?>
</details>
</body></html>

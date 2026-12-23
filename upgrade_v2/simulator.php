<?php
// =============================================================================
// UPGRADE V2 — MONEY & RISK SIMULATOR   (read-only: SELECT statements only)
//
//   upgrade_v2/simulator.php
//   upgrade_v2/simulator.php?pair=USDJPY&from=2020-01-01&payout=0.85&mtg=2&stake=10&bank=1000&runs=500
//
// Replays every stored win/loss in time order with a real money model and answers the questions a win rate
// cannot: how deep is the worst drawdown, how long is the worst losing streak, what is the expectancy per
// trade, and - by reshuffling the same trades 100s of times (Monte Carlo) - how bad could the ORDER of
// results have been (risk of ruin).
//
// Money model (per resolved trade, in units of one stake):
//   Direct win : +payout
//   MTG1 win   : -1 + mtg * payout      (first trade lost, second trade of size 'mtg' won)
//   loss       : -(1 + mtg)             (both attempts lost)
// =============================================================================
ini_set('display_errors', 1);
error_reporting(E_ALL);
set_time_limit(120);

require dirname(__DIR__) . '/db.php';          // provides $conn
mysqli_report(MYSQLI_REPORT_OFF);

$h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$date = function ($k, $def) { $v = $_GET[$k] ?? ''; return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : $def; };

$from   = $date('from', '2000-01-01');
$to     = $date('to', '2100-12-31');
$payout = max(0.1, min(2.0, (float)($_GET['payout'] ?? 0.85)));
$mtg    = max(0.0, min(10.0, (float)($_GET['mtg'] ?? 2.0)));
$stake  = max(0.01, min(1000000.0, (float)($_GET['stake'] ?? 10)));
$bank   = max(1.0, min(1e9, (float)($_GET['bank'] ?? 1000)));
$runs   = max(0, min(2000, (int)($_GET['runs'] ?? 500)));

$pairList = [];
if ($r = $conn->query('SELECT DISTINCT pair_name FROM prediction_trade_data ORDER BY pair_name')) {
    while ($x = $r->fetch_row()) $pairList[] = $x[0];
}
$pair = in_array($_GET['pair'] ?? '', $pairList, true) ? $_GET['pair'] : '';

$where = "p.signal_generation_ist >= '" . $conn->real_escape_string($from) . " 00:00:00'"
       . " AND p.signal_generation_ist <= '" . $conn->real_escape_string($to) . " 23:59:59'"
       . " AND p.trade_result IN ('win','loss')";
if ($pair !== '') $where .= " AND p.pair_name = '" . $conn->real_escape_string($pair) . "'";

// ---- load trades (time order) ----
$sql = "SELECT p.signal_generation_ist AS t, p.trade_result AS r, o.win_type AS wt
        FROM prediction_trade_data p
        LEFT JOIN trade_outcome_details o ON o.raw_trade_id = p.raw_trade_id
        WHERE $where ORDER BY p.signal_generation_ist, p.raw_trade_id";
$pnl = []; $years = []; $err = null;
$nDirect = $nMtg = $nLoss = 0;
if ($res = $conn->query($sql)) {
    while ($x = $res->fetch_assoc()) {
        if ($x['r'] === 'loss')          { $u = -(1 + $mtg);          $nLoss++; }
        elseif ($x['wt'] === 'MTG1')     { $u = -1 + $mtg * $payout;  $nMtg++; }
        else                             { $u = $payout;              $nDirect++; }
        $pnl[] = $u;
        $y = substr($x['t'], 0, 4);
        if (!isset($years[$y])) $years[$y] = ['n' => 0, 'u' => 0.0, 'w' => 0];
        $years[$y]['n']++; $years[$y]['u'] += $u; if ($x['r'] === 'win') $years[$y]['w']++;
    }
    $res->free();
} else { $err = $conn->error; }

$n = count($pnl);

// ---- replay ----
$cum = 0.0; $peak = 0.0; $maxDD = 0.0; $ddLen = 0; $maxDdLen = 0;
$lossRun = 0; $maxLossRun = 0; $curve = [];
foreach ($pnl as $i => $u) {
    $cum += $u;
    if ($cum > $peak) { $peak = $cum; $ddLen = 0; } else { $ddLen++; }
    $dd = $peak - $cum; if ($dd > $maxDD) $maxDD = $dd;
    if ($ddLen > $maxDdLen) $maxDdLen = $ddLen;
    if ($u < 0 && $pnl[$i] <= -(1 + $mtg) + 1e-9) { $lossRun++; if ($lossRun > $maxLossRun) $maxLossRun = $lossRun; } else { $lossRun = 0; }
    $curve[] = [$cum, $peak];
}
$total = $cum;
$ev = $n ? $total / $n : 0.0;
$wins = $nDirect + $nMtg;
$winRate = $n ? $wins / $n : null;

// break-even win rate for THIS money model, assuming the observed Direct/MTG1 mix
// (solved numerically: the loss share at which the average unit result is 0)
$beDirect = $n ? $nDirect / $n : 0; $beMtg = $n ? $nMtg / $n : 0;

// ---- Monte Carlo: same trades, random order ----
$mc = null;
if ($runs > 0 && $n >= 30) {
    $runs = min($runs, max(20, (int)floor(8000000 / $n)));
    $finals = []; $dds = []; $ruin = 0; $neg = 0;
    $bankUnits = $bank / $stake;                       // bankroll expressed in stakes
    $arr = $pnl;
    for ($r = 0; $r < $runs; $r++) {
        for ($i = $n - 1; $i > 0; $i--) {              // Fisher-Yates
            $j = mt_rand(0, $i); $tmp = $arr[$i]; $arr[$i] = $arr[$j]; $arr[$j] = $tmp;
        }
        $c = 0.0; $pk = 0.0; $md = 0.0; $dead = false;
        foreach ($arr as $u) {
            $c += $u;
            if ($c > $pk) $pk = $c; elseif ($pk - $c > $md) $md = $pk - $c;
            if (!$dead && $c <= -$bankUnits) $dead = true;
        }
        $finals[] = $c; $dds[] = $md; if ($dead) $ruin++; if ($c < 0) $neg++;
    }
    sort($finals); sort($dds);
    $pc = function (array $a, float $p) { return $a[(int)max(0, min(count($a) - 1, floor($p * (count($a) - 1))))]; };
    $mc = ['runs' => $runs, 'f5' => $pc($finals, .05), 'f50' => $pc($finals, .5), 'f95' => $pc($finals, .95),
           'd50' => $pc($dds, .5), 'd95' => $pc($dds, .95), 'ruin' => $ruin / $runs, 'neg' => $neg / $runs];
}

// ---- equity SVG (downsampled to <= 700 points) ----
$svg = '';
if ($n >= 2) {
    $W = 900; $H = 260; $pad = 8;
    $step = max(1, (int)ceil($n / 700));
    $pts = []; $pk = [];
    for ($i = 0; $i < $n; $i += $step) $pts[] = [$i, $curve[$i][0], $curve[$i][1]];
    $last = $n - 1; if ($pts[count($pts) - 1][0] !== $last) $pts[] = [$last, $curve[$last][0], $curve[$last][1]];
    $lo = min(0.0, min(array_column($pts, 1))); $hi = max(0.0, max(array_column($pts, 2)));
    if ($hi - $lo < 1e-9) $hi = $lo + 1;
    $X = function ($i) use ($W, $pad, $n) { return $pad + ($W - 2 * $pad) * $i / max(1, $n - 1); };
    $Y = function ($v) use ($H, $pad, $lo, $hi) { return $H - $pad - ($H - 2 * $pad) * ($v - $lo) / ($hi - $lo); };
    $eq = ''; $pe = '';
    foreach ($pts as $p) { $eq .= round($X($p[0]), 1) . ',' . round($Y($p[1]), 1) . ' '; $pe .= round($X($p[0]), 1) . ',' . round($Y($p[2]), 1) . ' '; }
    $svg = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" width="100%" style="max-width:' . $W . 'px;background:#fff;border:1px solid #ddd;border-radius:8px">'
         . '<line x1="' . $pad . '" x2="' . ($W - $pad) . '" y1="' . round($Y(0), 1) . '" y2="' . round($Y(0), 1) . '" stroke="#999" stroke-dasharray="4 3"/>'
         . '<polyline fill="none" stroke="#bbb" stroke-width="1" points="' . $pe . '"/>'
         . '<polyline fill="none" stroke="#1565c0" stroke-width="1.6" points="' . $eq . '"/>'
         . '<text x="' . ($pad + 4) . '" y="14" font-size="11" fill="#666">equity in stakes (blue) vs its running peak (grey); dashed = break-even line; ' . $h($n) . ' trades</text></svg>';
}

$money = function ($units) use ($stake) { return number_format($units * $stake, 2); };
$pct = function ($v) { return $v === null ? '—' : number_format(100 * $v, 1) . '%'; };
?><!doctype html>
<html><head><meta charset="utf-8"><title>Upgrade V2 Money Simulator</title>
<style>
body{font:14px Arial;margin:24px;background:#fafafa;color:#222}
h2{margin:0 0 4px} h3{margin:26px 0 8px} .sub{color:#666;margin-bottom:14px}
form{background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 14px;margin-bottom:14px}
form label{margin-right:14px;font-size:13px;display:inline-block;margin-bottom:4px} input,select{padding:5px;margin-left:4px} button{padding:6px 14px}
.card{display:inline-block;background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 16px;margin:0 10px 10px 0;min-width:150px;vertical-align:top}
.card b{display:block;font-size:22px} .card small{color:#666}
table{border-collapse:collapse;background:#fff} th,td{border:1px solid #ddd;padding:5px 9px;font-size:13px;text-align:right}
th{background:#222;color:#fff} td.k,th.k{text-align:left}
.pos{color:#1b7f3b;font-weight:bold}.neg{color:#b00020;font-weight:bold}
.note{background:#fff3cd;border:1px solid #e6d28a;padding:8px 10px;margin:10px 0;font-size:13px}
</style></head><body>
<h2>Money &amp; risk simulator</h2>
<div class="sub">Replays every stored win/loss in time order with a stake model. Read-only; all times IST. Win rate alone hides drawdowns - this shows them.</div>

<form method="get">
  <label>Pair <select name="pair"><option value="">all pairs</option><?php foreach ($pairList as $p) echo '<option' . ($p === $pair ? ' selected' : '') . '>' . $h($p) . '</option>'; ?></select></label>
  <label>From <input type="date" name="from" value="<?= $from === '2000-01-01' ? '' : $h($from) ?>"></label>
  <label>To <input type="date" name="to" value="<?= $to === '2100-12-31' ? '' : $h($to) ?>"></label>
  <label>Payout <input name="payout" size="4" value="<?= $h($payout) ?>" title="0.85 = win 85% of the stake"></label>
  <label>MTG1 size <input name="mtg" size="3" value="<?= $h($mtg) ?>" title="second attempt stake as a multiple of the first (2 = double)"></label>
  <label>Stake <input name="stake" size="5" value="<?= $h($stake) ?>"></label>
  <label>Bankroll <input name="bank" size="6" value="<?= $h($bank) ?>"></label>
  <label>Monte Carlo runs <input name="runs" size="4" value="<?= $h($runs) ?>" title="0 = off"></label>
  <button>Simulate</button>
</form>

<?php if ($err): ?><div class="note">SQL error: <?= $h($err) ?></div><?php endif; ?>
<?php if ($n < 1): ?><div class="note">No resolved trades for this selection.</div><?php else: ?>

<div>
  <div class="card">net result<b class="<?= $total >= 0 ? 'pos' : 'neg' ?>"><?= $money($total) ?></b><small><?= number_format($total, 1) ?> stakes over <?= $h($n) ?> trades</small></div>
  <div class="card">expectancy / trade<b class="<?= $ev >= 0 ? 'pos' : 'neg' ?>"><?= number_format($ev, 3) ?></b><small>stakes (positive = profitable system)</small></div>
  <div class="card">max drawdown<b><?= $money($maxDD) ?></b><small><?= number_format($maxDD, 1) ?> stakes = <?= number_format(100 * $maxDD * $stake / $bank, 0) ?>% of bankroll</small></div>
  <div class="card">longest losing streak<b><?= $h($maxLossRun) ?></b><small>full losses in a row</small></div>
  <div class="card">longest time under water<b><?= $h($maxDdLen) ?></b><small>trades without a new equity high</small></div>
</div>
<div>
  <div class="card">win rate<b><?= $pct($winRate) ?></b><small><?= $h($wins) ?> W / <?= $h($nLoss) ?> L</small></div>
  <div class="card">Direct wins<b><?= $h($nDirect) ?></b><small>+<?= $h($payout) ?> each</small></div>
  <div class="card">MTG1 wins<b><?= $h($nMtg) ?></b><small><?= number_format(-1 + $mtg * $payout, 2) ?> each (<?= $mtg * $payout > 1 ? 'profit' : 'still a net loss' ?>)</small></div>
  <div class="card">loss cost<b><?= number_format(-(1 + $mtg), 2) ?></b><small>stakes per full loss</small></div>
</div>

<?= $svg ?>

<?php if ($mc): ?>
<h3>Monte Carlo - same trades, <?= $h($mc['runs']) ?> random orders</h3>
<div>
  <div class="card">final result (5% / median / 95%)<b style="font-size:16px"><?= $money($mc['f5']) ?> / <?= $money($mc['f50']) ?> / <?= $money($mc['f95']) ?></b><small>the total never changes much - the path does</small></div>
  <div class="card">typical worst drawdown<b><?= $money($mc['d50']) ?></b><small>median over the shuffles</small></div>
  <div class="card">bad-luck drawdown (95%)<b><?= $money($mc['d95']) ?></b><small>plan your bankroll for this, not the historical one</small></div>
  <div class="card">risk of ruin<b class="<?= $mc['ruin'] > 0.05 ? 'neg' : 'pos' ?>"><?= $pct($mc['ruin']) ?></b><small>bankroll <?= $h($bank) ?> fully lost at some point</small></div>
</div>
<?php endif; ?>

<h3>Per year</h3>
<table><tr><th>Year</th><th>trades</th><th>win rate</th><th>result (stakes)</th><th>result (money)</th></tr>
<?php foreach ($years as $y => $v): ?>
<tr><td><?= $h($y) ?></td><td><?= $h($v['n']) ?></td><td><?= $pct($v['n'] ? $v['w'] / $v['n'] : null) ?></td>
    <td class="<?= $v['u'] >= 0 ? 'pos' : 'neg' ?>"><?= number_format($v['u'], 1) ?></td><td class="<?= $v['u'] >= 0 ? 'pos' : 'neg' ?>"><?= $money($v['u']) ?></td></tr>
<?php endforeach; ?></table>

<div class="note">Assumptions: a stored <b>loss</b> means the trade candle <i>and</i> MTG1 both lost; an MTG1 win recovers the first stake only if
<b>MTG1 size x payout &gt; 1</b>; no spreads, slippage, or limits on stake size. Change the payout / MTG1 size to match your broker.</div>
<?php endif; ?>
</body></html>

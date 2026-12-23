<?php
// =============================================================================
// UPGRADE V2 — STABLE EDGE FINDER   (read-only: SELECT statements only)
//
//   upgrade_v2/stable.php
//   upgrade_v2/stable.php?split=2021-01-01&payout=0.85&min_n=20
//
// Part 1: pair x hour HEAT-MAP of win rates (green = above break-even, red = below, grey = too few trades).
// Part 2: the OVERFITTING TEST. Cut history in two at "split". Find the pair+hour cells that looked profitable in
//         the earlier half ("train"), then check whether they still were in the later half ("test"). With 20 pairs
//         x ~8 hours = 160 cells, some always look great by pure luck; only cells that HOLD in the test half
//         are worth trusting. The summary line tells you how much of the "edge" was luck.
// =============================================================================
ini_set('display_errors', 1);
error_reporting(E_ALL);
set_time_limit(120);

require dirname(__DIR__) . '/db.php';          // provides $conn
mysqli_report(MYSQLI_REPORT_OFF);

$h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$date = function ($k, $def) { $v = $_GET[$k] ?? ''; return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : $def; };

$payout = max(0.1, min(2.0, (float)($_GET['payout'] ?? 0.85)));
$minN   = max(5, min(5000, (int)($_GET['min_n'] ?? 20)));
$be     = 1 / (1 + $payout);

// default split = middle of the stored date range
$minD = $maxD = null;
if ($r = $conn->query("SELECT DATE(MIN(signal_generation_ist)), DATE(MAX(signal_generation_ist)) FROM prediction_trade_data WHERE trade_result IN ('win','loss')")) {
    [$minD, $maxD] = $r->fetch_row(); $r->free();
}
$mid = ($minD && $maxD) ? date('Y-m-d', (int)((strtotime($minD) + strtotime($maxD)) / 2)) : '2021-01-01';
$split = $date('split', $mid);

function wilson(int $w, int $n, float $z = 1.96): array
{
    if ($n <= 0) return [0.0, 0.0];
    $p = $w / $n; $den = 1 + $z * $z / $n; $ctr = $p + $z * $z / (2 * $n);
    $mar = $z * sqrt(($p * (1 - $p) + $z * $z / (4 * $n)) / $n);
    return [max(0.0, ($ctr - $mar) / $den), min(1.0, ($ctr + $mar) / $den)];
}

// ---- counts per pair x hour x period ----
$cells = []; $hours = []; $pairs = []; $err = null;
$sql = "SELECT p.pair_name AS pr, HOUR(p.signal_generation_ist) AS hr,
               IF(p.signal_generation_ist < '" . $conn->real_escape_string($split) . " 00:00:00', 0, 1) AS per,
               SUM(p.trade_result = 'win') AS w, SUM(p.trade_result = 'loss') AS l
        FROM prediction_trade_data p
        WHERE p.trade_result IN ('win','loss')
        GROUP BY pr, hr, per";
if ($res = $conn->query($sql)) {
    while ($x = $res->fetch_assoc()) {
        $k = $x['pr'] . '|' . $x['hr'];
        if (!isset($cells[$k])) $cells[$k] = ['pr' => $x['pr'], 'hr' => (int)$x['hr'], 'w' => [0, 0], 'l' => [0, 0]];
        $cells[$k]['w'][(int)$x['per']] = (int)$x['w'];
        $cells[$k]['l'][(int)$x['per']] = (int)$x['l'];
        $hours[(int)$x['hr']] = true; $pairs[$x['pr']] = true;
    }
    $res->free();
} else { $err = $conn->error; }
ksort($hours); ksort($pairs);

$color = function ($rate, $n) use ($be, $minN) {
    if ($n < $minN || $rate === null) return '#eee';
    $d = max(-0.15, min(0.15, $rate - $be)) / 0.15;           // -1..1
    return $d >= 0 ? 'hsl(135,55%,' . round(92 - 38 * $d) . '%)' : 'hsl(0,65%,' . round(92 + 38 * $d) . '%)';
};
$pct = function ($v) { return $v === null ? '—' : number_format(100 * $v, 1) . '%'; };

// ---- train/test evaluation ----
$list = []; $trainEdges = 0; $held = 0; $faded = 0; $tw = 0; $tn = 0;
foreach ($cells as $k => &$c) {
    $c['tw'] = $c['w'][0]; $c['tl'] = $c['l'][0]; $c['sw'] = $c['w'][1]; $c['sl'] = $c['l'][1];
    $c['trn'] = $c['tw'] + $c['tl']; $c['tsn'] = $c['sw'] + $c['sl'];
    $c['trate'] = $c['trn'] ? $c['tw'] / $c['trn'] : null;
    $c['srate'] = $c['tsn'] ? $c['sw'] / $c['tsn'] : null;
    $c['aw'] = $c['tw'] + $c['sw']; $c['an'] = $c['trn'] + $c['tsn'];
    $c['arate'] = $c['an'] ? $c['aw'] / $c['an'] : null;
    if ($c['trn'] >= $minN && $c['tsn'] >= $minN && $c['trate'] > $be) {
        $trainEdges++;
        $tw += $c['sw']; $tn += $c['tsn'];
        if ($c['srate'] > $be) { $held++; $c['st'] = 'holds'; } else { $faded++; $c['st'] = 'faded'; }
        $list[] = $c;
    }
}
unset($c);
usort($list, function ($a, $b) { return $b['srate'] <=> $a['srate']; });
[$slo, $shi] = wilson($tw, $tn);
?><!doctype html>
<html><head><meta charset="utf-8"><title>Upgrade V2 Stable Edge Finder</title>
<style>
body{font:14px Arial;margin:24px;background:#fafafa;color:#222}
h2{margin:0 0 4px} h3{margin:26px 0 8px} .sub{color:#666;margin-bottom:14px}
form{background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 14px;margin-bottom:14px}
form label{margin-right:14px;font-size:13px;display:inline-block;margin-bottom:4px} input,select{padding:5px;margin-left:4px} button{padding:6px 14px}
.card{display:inline-block;background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 16px;margin:0 10px 10px 0;min-width:150px;vertical-align:top}
.card b{display:block;font-size:22px} .card small{color:#666}
table{border-collapse:collapse;background:#fff} th,td{border:1px solid #ddd;padding:5px 9px;font-size:13px;text-align:right}
th{background:#222;color:#fff} td.k,th.k{text-align:left}
.hm td{text-align:center;min-width:54px;padding:6px 4px;font-size:12px} .hm td small{display:block;color:#555;font-size:10px}
.good{background:#e6f6e6;color:#1b7f3b;font-weight:bold}.bad{background:#fde8e8;color:#b00020;font-weight:bold}
.note{background:#fff3cd;border:1px solid #e6d28a;padding:8px 10px;margin:10px 0;font-size:13px}
</style></head><body>
<h2>Stable edge finder</h2>
<div class="sub">Which pair + hour combinations are genuinely profitable, and which only looked good by luck? Read-only; hours are IST.</div>

<form method="get">
  <label>Split date <input type="date" name="split" value="<?= $h($split) ?>" title="before = train, from this date = test"></label>
  <label>Payout <input name="payout" size="4" value="<?= $h($payout) ?>"></label>
  <label>Min trades per half <input name="min_n" size="4" value="<?= $h($minN) ?>"></label>
  <button>Analyse</button>
  <span class="sub">data: <?= $h($minD) ?> to <?= $h($maxD) ?> | break-even <?= $pct($be) ?></span>
</form>
<?php if ($err): ?><div class="note">SQL error: <?= $h($err) ?></div><?php endif; ?>

<h3>1. Heat-map - all history (win rate per pair and IST hour)</h3>
<table class="hm"><tr><th class="k">pair</th><?php foreach ($hours as $hr => $_): ?><th><?= sprintf('%02d', $hr) ?>h</th><?php endforeach; ?></tr>
<?php foreach ($pairs as $pr => $_): ?>
<tr><td class="k"><b><?= $h($pr) ?></b></td>
<?php foreach ($hours as $hr => $__): $c = $cells[$pr . '|' . $hr] ?? null; ?>
  <td style="background:<?= $c ? $color($c['arate'], $c['an']) : '#fff' ?>"><?= $c ? $pct($c['arate']) . '<small>n=' . $c['an'] . '</small>' : '' ?></td>
<?php endforeach; ?></tr>
<?php endforeach; ?></table>
<div class="sub" style="margin-top:6px">Green = above break-even (<?= $pct($be) ?>), red = below, grey = fewer than <?= $h($minN) ?> trades.
Beware: a bright cell on its own proves little - see part 2.</div>

<h3>2. Did the edges survive? (train before <?= $h($split) ?> &rarr; test from <?= $h($split) ?>)</h3>
<?php if ($trainEdges === 0): ?>
<div class="note">No pair+hour cell had at least <?= $h($minN) ?> trades in both halves and a train win rate above break-even. Lower "min trades" or move the split date.</div>
<?php else: ?>
<div>
  <div class="card">looked like an edge in train<b><?= $h($trainEdges) ?></b><small>pair+hour cells above break-even</small></div>
  <div class="card">still above break-even in test<b class="<?= $held / $trainEdges >= 0.5 ? '' : '' ?>"><?= $h($held) ?></b><small><?= $pct($held / $trainEdges) ?> held</small></div>
  <div class="card">faded<b><?= $h($faded) ?></b><small>luck or a changed market</small></div>
  <div class="card">test win rate of ALL train-edge cells<b><?= $pct($tn ? $tw / $tn : null) ?></b><small>95% range <?= $pct($slo) ?> - <?= $pct($shi) ?>, n=<?= $h($tn) ?></small></div>
</div>
<div class="note"><b>How to read this:</b> if the test win rate of the train winners sits near break-even (<?= $pct($be) ?>) or the "held"
share is near 50%, picking the best-looking cells was mostly luck - do not trade them selectively. If the test win rate stays clearly above
break-even (its 95% range is entirely above <?= $pct($be) ?>), the edge is real and the "holds" rows are your candidates.</div>
<table><tr><th class="k">pair</th><th>hour</th><th>train trades</th><th>train win rate</th><th>test trades</th><th>test win rate</th><th>test 95% range</th><th class="k">result</th></tr>
<?php foreach ($list as $c): [$lo, $hi] = wilson($c['sw'], $c['tsn']); ?>
<tr><td class="k"><?= $h($c['pr']) ?></td><td><?= sprintf('%02d', $c['hr']) ?>:00</td>
    <td><?= $h($c['trn']) ?></td><td><?= $pct($c['trate']) ?></td>
    <td><?= $h($c['tsn']) ?></td><td><b><?= $pct($c['srate']) ?></b></td><td><?= $pct($lo) ?> - <?= $pct($hi) ?></td>
    <td class="k <?= $c['st'] === 'holds' ? ($lo > $be ? 'good' : '') : 'bad' ?>"><?= $c['st'] === 'holds' ? ($lo > $be ? 'holds (confirmed)' : 'holds (not yet certain)') : 'faded' ?></td></tr>
<?php endforeach; ?></table>
<?php endif; ?>
</body></html>

<?php
// =============================================================================
// UPGRADE V2 — DATA HEALTH AUDIT   (read-only: SELECT statements only, nothing is ever changed)
//
//   Open after a backfill / before trusting any report:   upgrade_v2/health.php
//
// Runs ~20 integrity checks on raw_trade_data / prediction_trade_data / trade_outcome_details
// (orphans, impossible times, trigger overwrites, duplicates, missing win_type ...), shows a
// year x month coverage heat-map so gaps in the dataset are visible at a glance, and a per-pair summary.
// =============================================================================
ini_set('display_errors', 1);
error_reporting(E_ALL);
set_time_limit(120);

require dirname(__DIR__) . '/db.php';          // provides $conn
mysqli_report(MYSQLI_REPORT_OFF);

function hq(mysqli $c, string $sql): array
{
    $out = [];
    $r = $c->query($sql);
    if (!$r) return ['__error' => $c->error];
    while ($x = $r->fetch_assoc()) $out[] = $x;
    $r->free();
    return $out;
}
function hone(mysqli $c, string $sql)
{
    $r = hq($c, $sql);
    if (isset($r['__error'])) return null;
    return $r ? array_values($r[0])[0] : 0;
}
$h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };

// ---------------------------------------------------------------------------
// The checks. 'fail' = data is wrong / unusable, 'warn' = suspicious, look at it.
// each: from + where -> count and a sample of offending rows.
// ---------------------------------------------------------------------------
$checks = [
  ['sev' => 'fail', 'title' => 'Raw signals without a prediction row',
   'why' => 'A signal was stored but its result row is missing (e.g. a failed insert).',
   'cols' => 'r.id, r.pair_name, r.signal_generation_ist', 'order' => 'r.id DESC',
   'from' => 'raw_trade_data r LEFT JOIN prediction_trade_data p ON p.raw_trade_id = r.id', 'where' => 'p.raw_trade_id IS NULL'],

  ['sev' => 'fail', 'title' => 'Prediction rows without raw data',
   'why' => 'A result exists but the 5 setup candles are gone.',
   'cols' => 'p.raw_trade_id, p.pair_name, p.signal_generation_ist', 'order' => 'p.raw_trade_id DESC',
   'from' => 'prediction_trade_data p LEFT JOIN raw_trade_data r ON r.id = p.raw_trade_id', 'where' => 'r.id IS NULL'],

  ['sev' => 'fail', 'title' => 'Outcome rows without a prediction row',
   'why' => 'trade_outcome_details points to a signal that does not exist.',
   'cols' => 'o.raw_trade_id, o.pair_name, o.signal_evaluation', 'order' => 'o.raw_trade_id DESC',
   'from' => 'trade_outcome_details o LEFT JOIN prediction_trade_data p ON p.raw_trade_id = o.raw_trade_id', 'where' => 'p.raw_trade_id IS NULL'],

  ['sev' => 'fail', 'title' => 'Win/loss prediction without an outcome row',
   'why' => 'Every win/loss must have time + price in trade_outcome_details.',
   'cols' => 'p.raw_trade_id, p.pair_name, p.trade_result, p.signal_generation_ist', 'order' => 'p.raw_trade_id DESC',
   'from' => 'prediction_trade_data p LEFT JOIN trade_outcome_details o ON o.raw_trade_id = p.raw_trade_id',
   'where' => "p.trade_result IN ('win','loss') AND o.raw_trade_id IS NULL"],

  ['sev' => 'fail', 'title' => 'Prediction result differs from outcome result',
   'why' => 'prediction_trade_data.trade_result and trade_outcome_details.trade_result disagree.',
   'cols' => 'p.raw_trade_id, p.pair_name, p.trade_result AS prediction, o.trade_result AS outcome', 'order' => 'p.raw_trade_id DESC',
   'from' => 'prediction_trade_data p JOIN trade_outcome_details o ON o.raw_trade_id = p.raw_trade_id', 'where' => 'o.trade_result <> p.trade_result'],

  ['sev' => 'fail', 'title' => 'Result decided BEFORE the signal was generated',
   'why' => 'signal_evaluation < signal_generation_ist is impossible (time-zone mix-up or trigger problem).',
   'cols' => 'p.raw_trade_id, p.pair_name, p.signal_generation_ist, p.signal_evaluation', 'order' => 'p.raw_trade_id DESC',
   'from' => 'prediction_trade_data p', 'where' => 'p.signal_evaluation < p.signal_generation_ist'],

  ['sev' => 'fail', 'title' => 'Result decided on a different day than the signal',
   'why' => 'The engine never carries a trade over midnight: both times must be the same IST date.',
   'cols' => 'p.raw_trade_id, p.pair_name, p.signal_generation_ist, p.signal_evaluation', 'order' => 'p.raw_trade_id DESC',
   'from' => 'prediction_trade_data p', 'where' => 'DATE(p.signal_evaluation) <> DATE(p.signal_generation_ist)'],

  ['sev' => 'fail', 'title' => 'Signal outside the 12:50-21:00 IST window',
   'why' => 'Rule of the system (also enforced by the DB trigger).',
   'cols' => 'p.raw_trade_id, p.pair_name, p.signal_generation_ist', 'order' => 'p.raw_trade_id DESC',
   'from' => 'prediction_trade_data p',
   'where' => "TIME(p.signal_generation_ist) < '12:50:00' OR TIME(p.signal_generation_ist) > '21:00:00'"],

  ['sev' => 'fail', 'title' => 'Result decided after the 21:30 IST session end',
   'why' => 'Trades must resolve by 21:30 IST.',
   'cols' => 'p.raw_trade_id, p.pair_name, p.signal_generation_ist, p.signal_evaluation', 'order' => 'p.raw_trade_id DESC',
   'from' => 'prediction_trade_data p', 'where' => "TIME(p.signal_evaluation) > '21:30:00'"],

  ['sev' => 'fail', 'title' => 'Win/loss whose evaluation time equals the signal time',
   'why' => 'Typical sign that a trigger or evaluator overwrote the real result time with the alert time.',
   'cols' => 'p.raw_trade_id, p.pair_name, p.trade_result, p.signal_generation_ist, p.signal_evaluation', 'order' => 'p.raw_trade_id DESC',
   'from' => 'prediction_trade_data p',
   'where' => "p.trade_result IN ('win','loss') AND p.signal_evaluation = p.signal_generation_ist"],

  ['sev' => 'fail', 'title' => 'Duplicate signals (same pair + same signal time)',
   'why' => 'The same alert candle stored more than once.',
   'cols' => 'd.pair_name, d.signal_generation_ist, d.c AS copies', 'order' => 'd.c DESC',
   'from' => '(SELECT pair_name, signal_generation_ist, COUNT(*) AS c FROM raw_trade_data GROUP BY pair_name, signal_generation_ist HAVING c > 1) d',
   'where' => '1=1'],

  ['sev' => 'fail', 'title' => 'Missing / non-positive price target',
   'why' => 'Every signal needs a target.',
   'cols' => 'p.raw_trade_id, p.pair_name, p.price_target', 'order' => 'p.raw_trade_id DESC',
   'from' => 'prediction_trade_data p', 'where' => 'p.price_target IS NULL OR p.price_target <= 0'],

  ['sev' => 'fail', 'title' => 'Signal or evaluation time is NULL',
   'why' => 'Both IST columns must always be filled.',
   'cols' => 'p.raw_trade_id, p.pair_name, p.signal_generation_ist, p.signal_evaluation', 'order' => 'p.raw_trade_id DESC',
   'from' => 'prediction_trade_data p', 'where' => 'p.signal_generation_ist IS NULL OR p.signal_evaluation IS NULL'],

  ['sev' => 'warn', 'title' => 'Win without win_type (Direct / MTG1)',
   'why' => 'Needed for the Direct-vs-MTG1 analysis. Re-run the evaluator or backfill for these rows.',
   'cols' => 'o.raw_trade_id, o.pair_name, o.signal_evaluation', 'order' => 'o.raw_trade_id DESC',
   'from' => 'trade_outcome_details o', 'where' => "o.trade_result = 'win' AND o.win_type IS NULL"],

  ['sev' => 'warn', 'title' => 'Loss that carries a win_type',
   'why' => 'win_type should be NULL for losses.',
   'cols' => 'o.raw_trade_id, o.pair_name, o.win_type', 'order' => 'o.raw_trade_id DESC',
   'from' => 'trade_outcome_details o', 'where' => "o.trade_result = 'loss' AND o.win_type IS NOT NULL"],

  ['sev' => 'warn', 'title' => 'Win/loss without a result price',
   'why' => 'win_loss_price is missing or not positive.',
   'cols' => 'o.raw_trade_id, o.pair_name, o.trade_result, o.win_loss_price', 'order' => 'o.raw_trade_id DESC',
   'from' => 'trade_outcome_details o', 'where' => "o.trade_result IN ('win','loss') AND (o.win_loss_price IS NULL OR o.win_loss_price <= 0)"],

  ['sev' => 'warn', 'title' => 'Signals on a weekend (IST)',
   'why' => 'The backfill skips Sat/Sun; live alerts on a weekend are unusual.',
   'cols' => 'p.raw_trade_id, p.pair_name, p.signal_generation_ist', 'order' => 'p.raw_trade_id DESC',
   'from' => 'prediction_trade_data p', 'where' => 'DAYOFWEEK(p.signal_generation_ist) IN (1,7)'],

  ['sev' => 'warn', 'title' => 'Unknown trade_result value',
   'why' => "Expected only: win, loss, setup_not_formed, pending.",
   'cols' => 'p.raw_trade_id, p.pair_name, p.trade_result', 'order' => 'p.raw_trade_id DESC',
   'from' => 'prediction_trade_data p', 'where' => "p.trade_result IS NULL OR p.trade_result NOT IN ('win','loss','setup_not_formed','pending')"],

  ['sev' => 'warn', 'title' => 'Still "pending" after 2 days',
   'why' => 'The evaluator never finished these signals.',
   'cols' => 'p.raw_trade_id, p.pair_name, p.signal_generation_ist', 'order' => 'p.raw_trade_id DESC',
   'from' => 'prediction_trade_data p', 'where' => "p.trade_result = 'pending' AND p.signal_generation_ist < (NOW() - INTERVAL 2 DAY)"],
];

// ---------------------------------------------------------------------------
// run
// ---------------------------------------------------------------------------
$tot = [
    'raw'        => hone($conn, 'SELECT COUNT(*) FROM raw_trade_data'),
    'prediction' => hone($conn, 'SELECT COUNT(*) FROM prediction_trade_data'),
    'outcome'    => hone($conn, 'SELECT COUNT(*) FROM trade_outcome_details'),
];
$range = hq($conn, 'SELECT MIN(signal_generation_ist) AS a, MAX(signal_generation_ist) AS b FROM prediction_trade_data');
$range = isset($range['__error']) || !$range ? ['a' => null, 'b' => null] : $range[0];

$results = []; $nFail = 0; $nWarn = 0; $nErr = 0;
foreach ($checks as $c) {
    $cnt = hone($conn, "SELECT COUNT(*) FROM {$c['from']} WHERE {$c['where']}");
    $res = ['c' => $c, 'count' => $cnt, 'sample' => [], 'error' => null];
    if ($cnt === null) { $res['error'] = $conn->error; $nErr++; }
    elseif ($cnt > 0) {
        $res['sample'] = hq($conn, "SELECT {$c['cols']} FROM {$c['from']} WHERE {$c['where']} ORDER BY {$c['order']} LIMIT 15");
        if ($c['sev'] === 'fail') $nFail++; else $nWarn++;
    }
    $results[] = $res;
}

// coverage heat-map: signals per year x month
$cov = hq($conn, 'SELECT YEAR(signal_generation_ist) AS y, MONTH(signal_generation_ist) AS m, COUNT(*) AS n
                  FROM prediction_trade_data WHERE signal_generation_ist IS NOT NULL GROUP BY y, m');
$grid = []; $maxN = 1; $minYm = null; $maxYm = null;
if (!isset($cov['__error'])) foreach ($cov as $r) {
    $y = (int)$r['y']; $m = (int)$r['m']; $n = (int)$r['n'];
    $grid[$y][$m] = $n; if ($n > $maxN) $maxN = $n;
    $ym = $y * 12 + $m - 1;
    if ($minYm === null || $ym < $minYm) $minYm = $ym;
    if ($maxYm === null || $ym > $maxYm) $maxYm = $ym;
}
ksort($grid);

// per-pair summary
$pairs = hq($conn, "SELECT pair_name, COUNT(*) AS n, SUM(trade_result='win') AS w, SUM(trade_result='loss') AS l,
                           SUM(trade_result='setup_not_formed') AS s, MIN(signal_generation_ist) AS first_t, MAX(signal_generation_ist) AS last_t
                    FROM prediction_trade_data GROUP BY pair_name ORDER BY pair_name");
?><!doctype html>
<html><head><meta charset="utf-8"><title>Upgrade V2 Health</title>
<style>
body{font:14px Arial;margin:24px;background:#fafafa;color:#222}
h2{margin:0 0 4px} h3{margin:26px 0 8px}
.sub{color:#666;margin-bottom:14px}
.card{display:inline-block;background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 16px;margin:0 10px 10px 0;min-width:130px}
.card b{display:block;font-size:22px}
.ok{color:#1b7f3b}.warn{color:#b26a00}.fail{color:#b00020}
.badge{display:inline-block;padding:2px 9px;border-radius:10px;font-size:12px;font-weight:bold;color:#fff}
.b-ok{background:#1b7f3b}.b-warn{background:#d98200}.b-fail{background:#c62828}.b-err{background:#666}
table{border-collapse:collapse;background:#fff;margin-bottom:6px} th,td{border:1px solid #ddd;padding:5px 9px;font-size:13px;text-align:left}
th{background:#222;color:#fff}
.chk{background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 14px;margin:8px 0}
.chk .why{color:#666;font-size:12px;margin:3px 0 0}
details summary{cursor:pointer;margin-top:6px;color:#1565c0}
.hm td{text-align:center;min-width:54px} .hm td.gap{background:#fde8e8;color:#b00020}
.note{background:#fff3cd;border:1px solid #e6d28a;padding:8px 10px;margin:10px 0;font-size:13px}
</style></head><body>
<h2>Data health audit</h2>
<div class="sub">Read-only. Checks the three trade tables for impossible or inconsistent data. All times are IST.</div>

<div>
  <div class="card">raw signals<b><?= $h($tot['raw']) ?></b></div>
  <div class="card">predictions<b><?= $h($tot['prediction']) ?></b></div>
  <div class="card">outcomes (win/loss)<b><?= $h($tot['outcome']) ?></b></div>
  <div class="card">first signal<b style="font-size:15px"><?= $h($range['a'] ?? '—') ?></b></div>
  <div class="card">last signal<b style="font-size:15px"><?= $h($range['b'] ?? '—') ?></b></div>
  <div class="card">verdict<b class="<?= $nFail ? 'fail' : ($nWarn ? 'warn' : 'ok') ?>">
    <?= $nFail ? $nFail . ' FAIL' : ($nWarn ? $nWarn . ' warning' . ($nWarn > 1 ? 's' : '') : 'ALL OK') ?></b></div>
</div>
<?php if ($nErr): ?><div class="note"><b><?= $nErr ?> check(s) could not run</b> (shown as "error" below) — usually a missing column. Run the SQL files in upgrade_v2 first.</div><?php endif; ?>

<h3>Integrity checks</h3>
<?php foreach ($results as $r): $c = $r['c'];
    if ($r['error'] !== null) { $cls = 'err'; $label = 'error'; }
    elseif ($r['count'] == 0)  { $cls = 'ok';  $label = 'OK'; }
    else { $cls = $c['sev']; $label = $c['sev'] === 'fail' ? 'FAIL' : 'WARN'; } ?>
  <div class="chk">
    <span class="badge b-<?= $cls ?>"><?= $h($label) ?></span>
    <b><?= $h($c['title']) ?></b>
    <?php if ($r['error'] === null && $r['count'] > 0): ?> — <b class="<?= $c['sev'] ?>"><?= $h(number_format((float)$r['count'])) ?></b> row(s)<?php endif; ?>
    <div class="why"><?= $h($c['why']) ?></div>
    <?php if ($r['error'] !== null): ?>
      <div class="why fail">SQL error: <?= $h($r['error']) ?></div>
    <?php elseif ($r['sample'] && !isset($r['sample']['__error'])): ?>
      <details><summary>show first <?= count($r['sample']) ?> example(s)</summary>
        <table><tr><?php foreach (array_keys($r['sample'][0]) as $col) echo '<th>' . $h($col) . '</th>'; ?></tr>
        <?php foreach ($r['sample'] as $row): ?><tr><?php foreach ($row as $v) echo '<td>' . $h($v) . '</td>'; ?></tr><?php endforeach; ?>
        </table></details>
    <?php endif; ?>
  </div>
<?php endforeach; ?>

<h3>Coverage — signals per month</h3>
<div class="sub">Red = a month with no signals inside the stored date range (a possible gap in the dataset or a stopped backfill).</div>
<?php if ($grid): ?>
<table class="hm"><tr><th>Year</th><?php for ($m = 1; $m <= 12; $m++) echo '<th>' . date('M', mktime(0, 0, 0, $m, 1)) . '</th>'; ?><th>Total</th></tr>
<?php foreach ($grid as $y => $months): $rowTotal = 0; ?>
  <tr><th><?= $h($y) ?></th>
  <?php for ($m = 1; $m <= 12; $m++):
      $n = $months[$m] ?? 0; $rowTotal += $n; $ym = $y * 12 + $m - 1;
      $inRange = ($minYm !== null && $ym >= $minYm && $ym <= $maxYm);
      if ($n > 0) { $a = round(0.12 + 0.6 * min(1, $n / $maxN), 2); echo '<td style="background:rgba(21,101,192,' . $a . ')">' . $h($n) . '</td>'; }
      elseif ($inRange) echo '<td class="gap">0</td>';
      else echo '<td style="color:#bbb">·</td>';
  endfor; ?>
  <td><b><?= $h($rowTotal) ?></b></td></tr>
<?php endforeach; ?></table>
<?php else: ?><div class="note">No signals in prediction_trade_data yet.</div><?php endif; ?>

<h3>Per pair</h3>
<?php if (!isset($pairs['__error']) && $pairs): ?>
<table><tr><th>Pair</th><th>Signals</th><th>Wins</th><th>Losses</th><th>Not formed</th><th>Win rate</th><th>First</th><th>Last</th></tr>
<?php foreach ($pairs as $p): $res = (int)$p['w'] + (int)$p['l']; ?>
  <tr><td><?= $h($p['pair_name']) ?></td><td><?= $h($p['n']) ?></td><td><?= $h($p['w']) ?></td><td><?= $h($p['l']) ?></td><td><?= $h($p['s']) ?></td>
      <td><?= $res ? $h(round(100 * $p['w'] / $res, 1)) . '%' : '—' ?></td><td><?= $h($p['first_t']) ?></td><td><?= $h($p['last_t']) ?></td></tr>
<?php endforeach; ?></table>
<?php endif; ?>
<?php $conn->close(); ?>
</body></html>

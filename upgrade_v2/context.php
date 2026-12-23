<?php
// =============================================================================
// UPGRADE V2 — CONTEXT LAB   (read-only: SELECT statements only)
//
//   upgrade_v2/context.php
//   upgrade_v2/context.php?pair=EURUSD&from=2020-01-01&payout=0.85
//
// Four questions the plain win rate cannot answer:
//   1. NEWS DAYS      - do trades on days with high-impact news win less than on quiet days?
//   2. CROWDING       - when several pairs signal in the SAME candle, are they winning/losing together?
//                       (correlated signals = one big bet, not several small ones)
//   3. MOMENTUM       - after a loss on a pair, is the next trade on that pair more/less likely to win?
//   4. SPEED          - do trades that resolve fast win more than slow ones? (minutes from signal to result)
// Every table has a 95% (Wilson) range and a verdict against the break-even rate.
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
$be     = 1 / (1 + $payout);

$pairList = [];
if ($r = $conn->query('SELECT DISTINCT pair_name FROM prediction_trade_data ORDER BY pair_name')) {
    while ($x = $r->fetch_row()) $pairList[] = $x[0];
}
$pair = in_array($_GET['pair'] ?? '', $pairList, true) ? $_GET['pair'] : '';

$where = "p.signal_generation_ist >= '" . $conn->real_escape_string($from) . " 00:00:00'"
       . " AND p.signal_generation_ist <= '" . $conn->real_escape_string($to) . " 23:59:59'"
       . " AND p.trade_result IN ('win','loss')";
if ($pair !== '') $where .= " AND p.pair_name = '" . $conn->real_escape_string($pair) . "'";

function wilson(int $w, int $n, float $z = 1.96): array
{
    if ($n <= 0) return [0.0, 0.0];
    $p = $w / $n; $den = 1 + $z * $z / $n; $ctr = $p + $z * $z / (2 * $n);
    $mar = $z * sqrt(($p * (1 - $p) + $z * $z / (4 * $n)) / $n);
    return [max(0.0, ($ctr - $mar) / $den), min(1.0, ($ctr + $mar) / $den)];
}
$pct = function ($v) { return $v === null ? '—' : number_format(100 * $v, 1) . '%'; };

// renders a bucket table: $b = [label => [wins, losses]]
$table = function (string $title, array $b) use ($h, $pct, $be) {
    echo '<table><tr><th class="k">' . $h($title) . '</th><th>trades</th><th>wins</th><th>losses</th><th>win rate</th><th>95% range</th><th class="k">verdict (min 30)</th></tr>';
    foreach ($b as $label => $wl) {
        $w = (int)$wl[0]; $l = (int)$wl[1]; $n = $w + $l;
        [$lo, $hi] = wilson($w, $n);
        if ($n < 30)        { $v = 'too few'; $c = 'na'; }
        elseif ($lo > $be)  { $v = 'edge'; $c = 'good'; }
        elseif ($hi < $be)  { $v = 'below break-even'; $c = 'bad'; }
        else                { $v = 'inconclusive'; $c = 'mid'; }
        echo '<tr><td class="k">' . $h($label) . '</td><td>' . $n . '</td><td>' . $w . '</td><td>' . $l . '</td><td><b>'
           . $pct($n ? $w / $n : null) . '</b></td><td>' . ($n ? $pct($lo) . ' – ' . $pct($hi) : '—') . '</td><td class="k ' . $c . '">' . $v . '</td></tr>';
    }
    echo '</table>';
};

$errs = [];

// ---- 1. news days ----
$news = [];
$sql = "SELECT COALESCE(e.mi, 0) AS mi, SUM(p.trade_result='win') AS w, SUM(p.trade_result='loss') AS l
        FROM prediction_trade_data p
        LEFT JOIN (SELECT event_date, MAX(impact) AS mi FROM economic_events GROUP BY event_date) e
               ON e.event_date = DATE(p.signal_generation_ist)
        WHERE $where GROUP BY mi ORDER BY mi";
if ($res = $conn->query($sql)) {
    $names = [0 => 'no news that day', 1 => 'highest impact 1 (low)', 2 => 'highest impact 2 (medium)', 3 => 'highest impact 3 (high)'];
    while ($x = $res->fetch_assoc()) $news[$names[(int)$x['mi']] ?? ('impact ' . $x['mi'])] = [$x['w'], $x['l']];
    $res->free();
} else { $errs[] = 'news: ' . $conn->error; }

// ---- load trades once for 2, 3, 4 ----
$rows = [];
$sql = "SELECT p.pair_name AS pr, p.signal_generation_ist AS t, p.signal_evaluation AS e, p.trade_result AS r
        FROM prediction_trade_data p WHERE $where ORDER BY p.signal_generation_ist, p.raw_trade_id";
if ($res = $conn->query($sql)) { while ($x = $res->fetch_assoc()) $rows[] = $x; $res->free(); } else { $errs[] = 'trades: ' . $conn->error; }

// ---- 2. crowding: signals sharing the same timestamp ----
$byTime = [];
foreach ($rows as $x) { $byTime[$x['t']][] = $x['r'] === 'win'; }
$crowd = ['1 pair alone' => [0, 0], '2 pairs same candle' => [0, 0], '3+ pairs same candle' => [0, 0]];
$allLose = 0; $events3 = 0; $worst = [];
foreach ($byTime as $t => $res) {
    $k = count($res) >= 3 ? '3+ pairs same candle' : (count($res) === 2 ? '2 pairs same candle' : '1 pair alone');
    foreach ($res as $win) $crowd[$k][$win ? 0 : 1]++;
    if (count($res) >= 3) { $events3++; if (!in_array(true, $res, true)) { $allLose++; $worst[] = [$t, count($res)]; } }
}
usort($worst, function ($a, $b) { return $b[1] <=> $a[1]; });

// ---- 3. momentum: result of previous trade on the same pair ----
$last = []; $mom = ['after a WIN on this pair' => [0, 0], 'after a LOSS on this pair' => [0, 0], 'after 2 losses in a row' => [0, 0]];
$prev2 = [];
foreach ($rows as $x) {
    $p = $x['pr']; $win = $x['r'] === 'win';
    if (isset($last[$p])) {
        $k = $last[$p] ? 'after a WIN on this pair' : 'after a LOSS on this pair';
        $mom[$k][$win ? 0 : 1]++;
        if (!$last[$p] && isset($prev2[$p]) && !$prev2[$p]) $mom['after 2 losses in a row'][$win ? 0 : 1]++;
    }
    $prev2[$p] = $last[$p] ?? null; $last[$p] = $win;
}

// ---- 4. speed: minutes from signal to result ----
$speed = ['<= 10 min' => [0, 0], '10-30 min' => [0, 0], '30-60 min' => [0, 0], '1-2 h' => [0, 0], '2-4 h' => [0, 0], '> 4 h' => [0, 0]];
foreach ($rows as $x) {
    $m = (strtotime($x['e']) - strtotime($x['t'])) / 60;
    $k = $m <= 10 ? '<= 10 min' : ($m <= 30 ? '10-30 min' : ($m <= 60 ? '30-60 min' : ($m <= 120 ? '1-2 h' : ($m <= 240 ? '2-4 h' : '> 4 h'))));
    $speed[$k][$x['r'] === 'win' ? 0 : 1]++;
}
?><!doctype html>
<html><head><meta charset="utf-8"><title>Upgrade V2 Context Lab</title>
<style>
body{font:14px Arial;margin:24px;background:#fafafa;color:#222}
h2{margin:0 0 4px} h3{margin:26px 0 8px} .sub{color:#666;margin-bottom:14px}
form{background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 14px;margin-bottom:14px}
form label{margin-right:14px;font-size:13px;display:inline-block;margin-bottom:4px} input,select{padding:5px;margin-left:4px} button{padding:6px 14px}
.card{display:inline-block;background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 16px;margin:0 10px 10px 0;min-width:150px;vertical-align:top}
.card b{display:block;font-size:22px} .card small{color:#666}
table{border-collapse:collapse;background:#fff} th,td{border:1px solid #ddd;padding:5px 9px;font-size:13px;text-align:right}
th{background:#222;color:#fff} td.k,th.k{text-align:left}
.good{background:#e6f6e6;color:#1b7f3b;font-weight:bold}.bad{background:#fde8e8;color:#b00020;font-weight:bold}.mid{color:#b26a00}.na{color:#999}
.note{background:#fff3cd;border:1px solid #e6d28a;padding:8px 10px;margin:10px 0;font-size:13px}
</style></head><body>
<h2>Context lab</h2>
<div class="sub">Does the win rate change with news, crowding, recent results or trade speed? Read-only; times IST. Break-even at payout <?= $h($payout) ?> is <?= $pct($be) ?>.</div>

<form method="get">
  <label>Pair <select name="pair"><option value="">all pairs</option><?php foreach ($pairList as $p) echo '<option' . ($p === $pair ? ' selected' : '') . '>' . $h($p) . '</option>'; ?></select></label>
  <label>From <input type="date" name="from" value="<?= $from === '2000-01-01' ? '' : $h($from) ?>"></label>
  <label>To <input type="date" name="to" value="<?= $to === '2100-12-31' ? '' : $h($to) ?>"></label>
  <label>Payout <input name="payout" size="4" value="<?= $h($payout) ?>"></label>
  <button>Show</button>
</form>
<?php foreach ($errs as $e): ?><div class="note">SQL error: <?= $h($e) ?></div><?php endforeach; ?>
<div class="card">resolved trades<b><?= count($rows) ?></b><small>wins + losses in selection</small></div>

<h3>1. News days</h3>
<?php $table('News on the signal day', $news); ?>
<div class="sub" style="margin-top:6px">Uses the highest impact level in <code>economic_events</code> on that IST date. The strategy already skips candles near news; this shows whether the rest of a news day is still weaker.</div>

<h3>2. Crowding - several pairs signalling in the same candle</h3>
<?php $table('Signals sharing one timestamp', $crowd); ?>
<div class="card" style="margin-top:10px">3+ pair events<b><?= $h($events3) ?></b><small>candles where 3 or more pairs signalled</small></div>
<div class="card" style="margin-top:10px">of those, ALL lost<b><?= $h($allLose) ?></b><small><?= $events3 ? $pct($allLose / $events3) : '—' ?> - correlated risk</small></div>
<?php if ($worst): ?><div class="sub">Biggest all-lose clusters: <?php foreach (array_slice($worst, 0, 5) as $w) echo $h($w[0]) . ' (' . $h($w[1]) . ' pairs) &nbsp; '; ?></div><?php endif; ?>
<div class="sub">If clustered signals win and lose together, size them as ONE bet (USD pairs mostly move on the same news).</div>

<h3>3. Momentum - the previous trade on the same pair</h3>
<?php $table('Previous result', $mom); ?>
<div class="sub" style="margin-top:6px">If "after a LOSS" is no different from "after a WIN", results are independent and a pause after a loss is superstition.</div>

<h3>4. Speed - minutes from signal to result</h3>
<?php $table('Time to result', $speed); ?>
<div class="sub" style="margin-top:6px">A pattern here could become a filter, e.g. skipping setups whose target is usually reached slowly.</div>
</body></html>

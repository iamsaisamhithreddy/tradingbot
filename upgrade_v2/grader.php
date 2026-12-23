<?php
// =============================================================================
// UPGRADE V2 — SIGNAL GRADER   (read-only: SELECT statements only)
//
//   upgrade_v2/grader.php                                         form + cheat-sheet
//   upgrade_v2/grader.php?pair=EURUSD&case=UP-2a-c3-wick&time=15:35&as_of=2025-01-01
//   upgrade_v2/grader.php?pair=EURUSD&case=UP-2a-c3-wick&time=15:35&json=1     <- for alerts / other scripts
//
// Grades ONE setup A-D from how similar setups performed in the stored history.
// Similar = same setup type, same IST hour, same pair - but each narrower level is "shrunk" toward the wider
// one (empirical Bayes), so 3 lucky wins on a rare pair+hour cannot produce an "A". The chain is
//     all trades  ->  this setup type  ->  + this hour  ->  + this pair
// "as_of" uses only trades BEFORE that date, so you can check how the grader would have judged the past
// without peeking at the future.
//
//   A  whole 95% range above break-even        B  estimate above break-even, not certain
//   C  about break-even (within 3 points)      D  below break-even
// =============================================================================
ini_set('display_errors', 1);
error_reporting(E_ALL);
set_time_limit(60);

require dirname(__DIR__) . '/db.php';          // provides $conn
mysqli_report(MYSQLI_REPORT_OFF);

$h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$pct = function ($v) { return $v === null ? '—' : number_format(100 * $v, 1) . '%'; };

$CASE = "COALESCE(NULLIF(SUBSTRING_INDEX(SUBSTRING_INDEX(p.reason,' ',2),' ',-1),''),'unknown')";

$payout = max(0.1, min(2.0, (float)($_GET['payout'] ?? 0.85)));
$k      = max(1, min(500, (int)($_GET['k'] ?? 20)));          // shrinkage strength (pseudo-trades)
$be     = 1 / (1 + $payout);
$asOf   = (isset($_GET['as_of']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['as_of'])) ? $_GET['as_of'] : '';
$json   = !empty($_GET['json']);

$base = "p.trade_result IN ('win','loss')";
if ($asOf !== '') $base .= " AND p.signal_generation_ist < '" . $conn->real_escape_string($asOf) . " 00:00:00'";

// choices
$pairList = []; $caseList = [];
if ($r = $conn->query('SELECT DISTINCT pair_name FROM prediction_trade_data ORDER BY pair_name')) { while ($x = $r->fetch_row()) $pairList[] = $x[0]; }
if ($r = $conn->query("SELECT $CASE AS c FROM prediction_trade_data p WHERE p.trade_result IN ('win','loss') GROUP BY c ORDER BY c")) { while ($x = $r->fetch_row()) $caseList[] = $x[0]; }

$pair = in_array($_GET['pair'] ?? '', $pairList, true) ? $_GET['pair'] : '';
$case = in_array($_GET['case'] ?? '', $caseList, true) ? $_GET['case'] : '';
$hour = null;
if (isset($_GET['time']) && preg_match('/(\d{1,2}):\d{2}/', $_GET['time'], $m) && (int)$m[1] <= 23) $hour = (int)$m[1];

function counts(mysqli $conn, string $where): array
{
    $r = $conn->query("SELECT COALESCE(SUM(p.trade_result='win'),0), COALESCE(SUM(p.trade_result='loss'),0) FROM prediction_trade_data p WHERE $where");
    if (!$r) return [0, 0];
    $x = $r->fetch_row(); $r->free();
    return [(int)$x[0], (int)$x[1]];
}

$grade = null; $chain = [];
if ($pair !== '' && $case !== '' && $hour !== null) {
    $ec = $conn->real_escape_string($case); $ep = $conn->real_escape_string($pair);
    $levels = [
        ['all trades',                          $base],
        ["setup $case",                         "$base AND $CASE = '$ec'"],
        ["+ hour " . sprintf('%02d', $hour),     "$base AND $CASE = '$ec' AND HOUR(p.signal_generation_ist) = $hour"],
        ["+ pair $pair",                        "$base AND $CASE = '$ec' AND HOUR(p.signal_generation_ist) = $hour AND p.pair_name = '$ep'"],
    ];
    $prior = null; $a = $b = 0.0;
    foreach ($levels as $i => $lv) {
        [$w, $l] = counts($conn, $lv[1]); $n = $w + $l;
        if ($i === 0) { $prior = $n ? $w / $n : $be; $a = $w + 1; $b = $l + 1; $est = $n ? ($w + 1) / ($n + 2) : $be; }
        else {
            $a = $w + $k * $prior; $b = $l + $k * (1 - $prior);
            $est = $a / ($a + $b);
        }
        $chain[] = ['name' => $lv[0], 'w' => $w, 'l' => $l, 'n' => $n, 'raw' => $n ? $w / $n : null, 'est' => $est];
        $prior = $est;
    }
    $mean = $a / ($a + $b);
    $sd = sqrt($a * $b / (($a + $b) * ($a + $b) * ($a + $b + 1)));
    $lower = $mean - 1.96 * $sd; $upper = $mean + 1.96 * $sd;
    if ($lower > $be)              $grade = 'A';
    elseif ($mean > $be + 0.02)    $grade = 'B';
    elseif ($mean >= $be - 0.03)   $grade = 'C';
    else                           $grade = 'D';
    $grade = ['g' => $grade, 'est' => $mean, 'lo' => $lower, 'hi' => $upper, 'n' => $chain[3]['n']];
}

if ($json) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($grade ? ['ok' => true, 'grade' => $grade['g'], 'estimate' => round($grade['est'], 4), 'low' => round($grade['lo'], 4),
        'high' => round($grade['hi'], 4), 'break_even' => round($be, 4), 'similar_trades' => $grade['n'], 'as_of' => $asOf ?: null]
        : ['ok' => false, 'error' => 'need valid pair, case and time (HH:MM, IST)']);
    exit;
}

// ---- cheat-sheet: setup type x hour, shrunk toward the setup-type rate ----
$sheet = [];
$sql = "SELECT $CASE AS c, HOUR(p.signal_generation_ist) AS hr, SUM(p.trade_result='win') AS w, SUM(p.trade_result='loss') AS l
        FROM prediction_trade_data p WHERE $base" . ($pair !== '' ? " AND p.pair_name = '" . $conn->real_escape_string($pair) . "'" : '') . " GROUP BY c, hr";
$tmp = []; $ct = [];
if ($res = $conn->query($sql)) {
    while ($x = $res->fetch_assoc()) {
        $tmp[] = $x;
        $ct[$x['c']][0] = ($ct[$x['c']][0] ?? 0) + $x['w']; $ct[$x['c']][1] = ($ct[$x['c']][1] ?? 0) + $x['l'];
    }
    $res->free();
}
foreach ($tmp as $x) {
    $w = (int)$x['w']; $l = (int)$x['l']; $n = $w + $l; if ($n < 10) continue;
    $cw = $ct[$x['c']][0]; $cl = $ct[$x['c']][1]; $cp = ($cw + $cl) ? $cw / ($cw + $cl) : $be;
    $a = $w + $k * $cp; $b = $l + $k * (1 - $cp); $mean = $a / ($a + $b);
    $sd = sqrt($a * $b / (($a + $b) * ($a + $b) * ($a + $b + 1)));
    $sheet[] = ['c' => $x['c'], 'hr' => (int)$x['hr'], 'n' => $n, 'raw' => $w / $n, 'est' => $mean, 'lo' => $mean - 1.96 * $sd];
}
usort($sheet, function ($p, $q) { return $q['lo'] <=> $p['lo']; });
$gc = ['A' => '#1b7f3b', 'B' => '#5a9a2b', 'C' => '#b26a00', 'D' => '#b00020'];
?><!doctype html>
<html><head><meta charset="utf-8"><title>Upgrade V2 Signal Grader</title>
<style>
body{font:14px Arial;margin:24px;background:#fafafa;color:#222}
h2{margin:0 0 4px} h3{margin:26px 0 8px} .sub{color:#666;margin-bottom:14px}
form{background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 14px;margin-bottom:14px}
form label{margin-right:14px;font-size:13px;display:inline-block;margin-bottom:4px} input,select{padding:5px;margin-left:4px} button{padding:6px 14px}
.card{display:inline-block;background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 16px;margin:0 10px 10px 0;min-width:150px;vertical-align:top}
.card b{display:block;font-size:22px} .card small{color:#666}
.grade{font-size:64px;font-weight:bold;line-height:1}
table{border-collapse:collapse;background:#fff} th,td{border:1px solid #ddd;padding:5px 9px;font-size:13px;text-align:right}
th{background:#222;color:#fff} td.k,th.k{text-align:left}
.note{background:#fff3cd;border:1px solid #e6d28a;padding:8px 10px;margin:10px 0;font-size:13px}
</style></head><body>
<h2>Signal grader</h2>
<div class="sub">How good is THIS setup, judged by similar past trades? Small samples are pulled toward the wider average, so luck can't buy an A. Read-only; hour is IST. Break-even at payout <?= $h($payout) ?>: <?= $pct($be) ?>.</div>

<form method="get">
  <label>Pair <select name="pair"><option value="">-</option><?php foreach ($pairList as $p) echo '<option' . ($p === $pair ? ' selected' : '') . '>' . $h($p) . '</option>'; ?></select></label>
  <label>Setup type <select name="case"><option value="">-</option><?php foreach ($caseList as $c) echo '<option' . ($c === $case ? ' selected' : '') . '>' . $h($c) . '</option>'; ?></select></label>
  <label>Signal time (IST) <input type="time" name="time" value="<?= $hour !== null ? sprintf('%02d', $hour) . ':00' : '' ?>"></label>
  <label>As of <input type="date" name="as_of" value="<?= $h($asOf) ?>" title="use only trades before this date"></label>
  <label>Payout <input name="payout" size="4" value="<?= $h($payout) ?>"></label>
  <label>Shrinkage <input name="k" size="3" value="<?= $h($k) ?>" title="higher = trust the wider average longer"></label>
  <button>Grade it</button>
</form>

<?php if ($grade): ?>
<div>
  <div class="card"><span class="grade" style="color:<?= $gc[$grade['g']] ?>"><?= $h($grade['g']) ?></span><small>grade</small></div>
  <div class="card">expected win rate<b><?= $pct($grade['est']) ?></b><small>95% range <?= $pct($grade['lo']) ?> - <?= $pct($grade['hi']) ?></small></div>
  <div class="card">vs break-even<b><?= ($grade['est'] >= $be ? '+' : '') . number_format(100 * ($grade['est'] - $be), 1) ?> pts</b><small>break-even <?= $pct($be) ?></small></div>
  <div class="card">exact matches<b><?= $h($grade['n']) ?></b><small>same pair + setup + hour</small></div>
</div>
<table><tr><th class="k">level</th><th>trades</th><th>wins</th><th>losses</th><th>raw win rate</th><th>shrunk estimate</th></tr>
<?php foreach ($chain as $c): ?><tr><td class="k"><?= $h($c['name']) ?></td><td><?= $c['n'] ?></td><td><?= $c['w'] ?></td><td><?= $c['l'] ?></td><td><?= $pct($c['raw']) ?></td><td><b><?= $pct($c['est']) ?></b></td></tr><?php endforeach; ?>
</table>
<div class="sub" style="margin-top:6px">Each row's estimate = (its wins + shrinkage × the row above's estimate) / (its trades + shrinkage). With few exact matches the answer stays close to the broader rows.
JSON for scripts: <code>grader.php?pair=<?= $h($pair) ?>&amp;case=<?= $h($case) ?>&amp;time=<?= sprintf('%02d:00', $hour) ?>&amp;json=1</code></div>
<?php elseif (isset($_GET['pair']) || isset($_GET['case'])): ?>
<div class="note">Pick a pair, a setup type and a time.</div>
<?php endif; ?>

<h3>Cheat-sheet - best and worst setup type + hour<?= $pair !== '' ? ' for ' . $h($pair) : ' (all pairs)' ?></h3>
<?php if (!$sheet): ?><div class="note">No setup type + hour has 10 or more resolved trades yet.</div><?php else: ?>
<table><tr><th class="k">setup type</th><th>hour</th><th>trades</th><th>raw win rate</th><th>shrunk estimate</th><th>lower bound</th><th class="k">grade</th></tr>
<?php
$show = count($sheet) > 30 ? array_merge(array_slice($sheet, 0, 15), array_slice($sheet, -15)) : $sheet;
foreach ($show as $s):
    $g = $s['lo'] > $be ? 'A' : ($s['est'] > $be + 0.02 ? 'B' : ($s['est'] >= $be - 0.03 ? 'C' : 'D')); ?>
<tr><td class="k"><?= $h($s['c']) ?></td><td><?= sprintf('%02d:00', $s['hr']) ?></td><td><?= $s['n'] ?></td><td><?= $pct($s['raw']) ?></td><td><b><?= $pct($s['est']) ?></b></td><td><?= $pct($s['lo']) ?></td><td class="k" style="color:<?= $gc[$g] ?>;font-weight:bold"><?= $g ?></td></tr>
<?php endforeach; ?></table>
<div class="sub" style="margin-top:6px">Top 15 and bottom 15 by lower bound (setup types with at least 10 trades in that hour).</div>
<?php endif; ?>
</body></html>

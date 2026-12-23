<?php
// =============================================================================
// UPGRADE V2 — EDGE EXPLORER   (read-only: SELECT statements only)
//
//   upgrade_v2/insights.php                               (all data, grouped by hour)
//   upgrade_v2/insights.php?dim=hour_season&pair=USDJPY&from=2016-01-01&to=2026-05-31
//   add &csv=1 to download the table
//
// Slice the stored results by hour / pair / setup type / weekday / month / year / season ... and see for each
// slice not just the win rate but the 95% confidence interval, whether it clears break-even, and a verdict.
// A small sample can show 90% by luck - this page refuses to call that an edge.
// =============================================================================
ini_set('display_errors', 1);
error_reporting(E_ALL);
set_time_limit(120);

require dirname(__DIR__) . '/db.php';          // provides $conn
mysqli_report(MYSQLI_REPORT_OFF);

$h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };

// ---- what you can slice by (whitelist: the SQL expression is never taken from the URL) ----
$dims = [
  'hour'        => ['Hour of day (IST)',                "LPAD(HOUR(p.signal_generation_ist),2,'0')"],
  'hour_season' => ['Hour x season (DST check)',        "CONCAT(IF(MONTH(p.signal_generation_ist) BETWEEN 4 AND 9,'Summer ','Winter '), LPAD(HOUR(p.signal_generation_ist),2,'0'), ':00')"],
  'pair'        => ['Pair',                             'p.pair_name'],
  'case'        => ['Setup type (UP-weak, DOWN-2c-c2-high ...)', "COALESCE(NULLIF(SUBSTRING_INDEX(SUBSTRING_INDEX(p.reason,' ',2),' ',-1),''),'unknown')"],
  'direction'   => ['Direction (UP / DOWN)',            'p.trade_direction'],
  'dow'         => ['Weekday',                          "CONCAT(DAYOFWEEK(p.signal_generation_ist),' ',DAYNAME(p.signal_generation_ist))"],
  'month'       => ['Month',                            "DATE_FORMAT(p.signal_generation_ist,'%Y-%m')"],
  'year'        => ['Year',                             'YEAR(p.signal_generation_ist)'],
  'season'      => ['Season (Summer Apr-Sep / Winter Oct-Mar)', "IF(MONTH(p.signal_generation_ist) BETWEEN 4 AND 9,'Summer','Winter')"],
];

// ---- inputs (validated, then safe to put in SQL) ----
$date = function ($k, $def) { $v = $_GET[$k] ?? ''; return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : $def; };
$from   = $date('from', '2000-01-01');
$to     = $date('to', '2100-12-31');
$dim    = isset($dims[$_GET['dim'] ?? '']) ? $_GET['dim'] : 'hour';
$payout = max(0.1, min(2.0, (float)($_GET['payout'] ?? 0.85)));
$minN   = max(1, min(10000, (int)($_GET['min_n'] ?? 30)));
$breakEven = 1 / (1 + $payout);                         // simple break-even (no martingale)
$mtgSize = max(0.0, min(10.0, (float)($_GET['mtg'] ?? 2.0)));   // MTG1 stake as a multiple of the first stake
// Real break-even for the FULL win rate (wins incl. MTG1): a full loss costs 1+mtg stakes, an MTG1 win only +(mtg*payout-1).
function eff_be(float $payout, float $mtg, int $w, int $m): float
{
    $s = $w > 0 ? $m / $w : 0.0;
    $avg = (1 - $s) * $payout + $s * ($mtg * $payout - 1);
    return $avg <= 0 ? 1.0 : (1 + $mtg) / ($avg + 1 + $mtg);
}

$pairList = [];
if ($r = $conn->query('SELECT DISTINCT pair_name FROM prediction_trade_data ORDER BY pair_name')) {
    while ($x = $r->fetch_row()) $pairList[] = $x[0];
}
$pair = in_array($_GET['pair'] ?? '', $pairList, true) ? $_GET['pair'] : '';

$where = "p.signal_generation_ist >= '" . $conn->real_escape_string($from) . " 00:00:00'"
       . " AND p.signal_generation_ist <= '" . $conn->real_escape_string($to) . " 23:59:59'";
if ($pair !== '') $where .= " AND p.pair_name = '" . $conn->real_escape_string($pair) . "'";

// Wilson score interval: the honest range for a win rate measured on n trades
function wilson(int $w, int $n, float $z = 1.96): array
{
    if ($n <= 0) return [0.0, 0.0];
    $p = $w / $n; $den = 1 + $z * $z / $n; $ctr = $p + $z * $z / (2 * $n);
    $mar = $z * sqrt(($p * (1 - $p) + $z * $z / (4 * $n)) / $n);
    return [max(0.0, ($ctr - $mar) / $den), min(1.0, ($ctr + $mar) / $den)];
}

// ---- main table ----
$expr = $dims[$dim][1];
$mkSql = function ($join) use ($expr, $where) {
    return "SELECT $expr AS k, COUNT(*) AS total,
               SUM(p.trade_result = 'win') AS w, SUM(p.trade_result = 'loss') AS l,
               SUM(p.trade_result = 'setup_not_formed') AS s,
               " . ($join ? "SUM(p.trade_result = 'win' AND o.win_type = 'MTG1')" : "0") . " AS m
        FROM prediction_trade_data p " . ($join ? "LEFT JOIN trade_outcome_details o ON o.raw_trade_id = p.raw_trade_id " : "") . "
        WHERE $where
        GROUP BY k ORDER BY k";
};
$sql = $mkSql(true);
$rows = []; $err = null;
$res = $conn->query($sql);
if (!$res) { $res = $conn->query($mkSql(false)); }   // win_type column missing -> MTG-blind fallback
if ($res) {
    while ($x = $res->fetch_assoc()) {
        $w = (int)$x['w']; $l = (int)$x['l']; $n = $w + $l;
        [$lo, $hi] = wilson($w, $n);
        $rate = $n ? $w / $n : null;
        $be = eff_be($payout, $mtgSize, $w, (int)$x['m']);
        if ($n < $minN)            { $verdict = 'too few trades'; $vc = 'na'; }
        elseif ($lo > $be)         { $verdict = 'edge (clears break-even)'; $vc = 'good'; }
        elseif ($hi < $be)         { $verdict = 'below break-even'; $vc = 'bad'; }
        else                       { $verdict = 'inconclusive'; $vc = 'mid'; }
        $label = (string)$x['k'];
        if ($dim === 'dow') $label = preg_replace('/^\d+ /', '', $label);
        $rows[] = ['k' => $label, 'total' => (int)$x['total'], 'w' => $w, 'l' => $l, 'n' => $n, 's' => (int)$x['s'], 'm' => (int)$x['m'],
                   'be' => $be, 'rate' => $rate, 'lo' => $lo, 'hi' => $hi, 'v' => $verdict, 'vc' => $vc];
    }
    $res->free();
} else { $err = $conn->error; }

// ---- CSV download ----
if (!empty($_GET['csv']) && !$err) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="edge_' . $dim . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, [$dims[$dim][0], 'signals', 'resolved', 'wins', 'losses', 'setup_not_formed', 'win_rate', 'ci95_low', 'ci95_high', 'break_even', 'verdict']);
    foreach ($rows as $r) fputcsv($o, [$r['k'], $r['total'], $r['n'], $r['w'], $r['l'], $r['s'],
        $r['rate'] === null ? '' : round($r['rate'], 4), round($r['lo'], 4), round($r['hi'], 4), round($r['be'], 4), $r['v']]);
    fclose($o);
    exit;
}

// ---- headline numbers + Direct vs MTG1 ----
$tm = array_sum(array_column($rows, 'm')); $tw = array_sum(array_column($rows, 'w')); $tl = array_sum(array_column($rows, 'l')); $tn = $tw + $tl;
[$tlo, $thi] = wilson($tw, $tn);
$tbe = eff_be($payout, $mtgSize, $tw, $tm);

$mix = []; $mixErr = null;
$mixSql = "SELECT YEAR(p.signal_generation_ist) AS y,
                  SUM(o.trade_result = 'win' AND o.win_type = 'Direct') AS d,
                  SUM(o.trade_result = 'win' AND o.win_type = 'MTG1')   AS m,
                  SUM(o.trade_result = 'win' AND o.win_type IS NULL)    AS u,
                  SUM(o.trade_result = 'loss')                          AS l
           FROM prediction_trade_data p
           JOIN trade_outcome_details o ON o.raw_trade_id = p.raw_trade_id
           WHERE $where GROUP BY y ORDER BY y";
if ($res = $conn->query($mixSql)) { while ($x = $res->fetch_assoc()) $mix[] = $x; $res->free(); } else { $mixErr = $conn->error; }
$md = array_sum(array_column($mix, 'd')); $mm = array_sum(array_column($mix, 'm')); $ml = array_sum(array_column($mix, 'l'));
$mu = array_sum(array_column($mix, 'u'));

$pct = function ($v) { return $v === null ? '—' : number_format(100 * $v, 1) . '%'; };
$q = function (array $over) { return '?' . http_build_query(array_merge($_GET, $over)); };
?><!doctype html>
<html><head><meta charset="utf-8"><title>Upgrade V2 Edge Explorer</title>
<style>
body{font:14px Arial;margin:24px;background:#fafafa;color:#222}
h2{margin:0 0 4px} h3{margin:26px 0 8px} .sub{color:#666;margin-bottom:14px}
form{background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 14px;margin-bottom:14px}
form label{margin-right:14px;font-size:13px;display:inline-block;margin-bottom:4px} input,select{padding:5px;margin-left:4px} button{padding:6px 14px}
.card{display:inline-block;background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px 16px;margin:0 10px 10px 0;min-width:140px}
.card b{display:block;font-size:22px} .card small{color:#666}
table{border-collapse:collapse;background:#fff} th,td{border:1px solid #ddd;padding:5px 9px;font-size:13px;text-align:right}
th{background:#222;color:#fff} td.k,th.k{text-align:left}
.bar{position:relative;width:170px;height:12px;background:#eee;border-radius:6px;display:inline-block;vertical-align:middle}
.bar i{position:absolute;top:0;bottom:0;border-radius:6px;background:#90caf9}
.bar u{position:absolute;top:-2px;bottom:-2px;width:2px;background:#c62828}
.good{background:#e6f6e6;color:#1b7f3b;font-weight:bold}.bad{background:#fde8e8;color:#b00020;font-weight:bold}.mid{color:#b26a00}.na{color:#999}
.note{background:#fff3cd;border:1px solid #e6d28a;padding:8px 10px;margin:10px 0;font-size:13px}
</style></head><body>
<h2>Edge explorer</h2>
<div class="sub">Where does the strategy actually win? Win rate with a 95% confidence range, compared with the break-even rate. Read-only; all times IST.</div>

<form method="get">
  <label>Slice by <select name="dim"><?php foreach ($dims as $k => $d) echo '<option value="' . $h($k) . '"' . ($k === $dim ? ' selected' : '') . '>' . $h($d[0]) . '</option>'; ?></select></label>
  <label>Pair <select name="pair"><option value="">all pairs</option><?php foreach ($pairList as $p) echo '<option' . ($p === $pair ? ' selected' : '') . '>' . $h($p) . '</option>'; ?></select></label>
  <label>From <input type="date" name="from" value="<?= $from === '2000-01-01' ? '' : $h($from) ?>"></label>
  <label>To <input type="date" name="to" value="<?= $to === '2100-12-31' ? '' : $h($to) ?>"></label>
  <label>Payout <input name="payout" size="4" value="<?= $h($payout) ?>" title="0.85 = you win 85% of the stake"></label>
  <label>MTG1 size <input name="mtg" size="3" value="<?= $h($mtgSize) ?>" title="second stake as a multiple of the first; sets the real break-even"></label>
  <label>Min trades <input name="min_n" size="4" value="<?= $h($minN) ?>" title="slices with fewer resolved trades are not judged"></label>
  <button>Show</button>
  <a href="<?= $h($q(['csv' => 1])) ?>">download CSV</a>
</form>

<?php if ($err): ?><div class="note">SQL error: <?= $h($err) ?></div><?php endif; ?>

<div>
  <div class="card">resolved trades<b><?= $h($tn) ?></b><small><?= $h($tw) ?> W / <?= $h($tl) ?> L</small></div>
  <div class="card">win rate<b><?= $tn ? $pct($tw / $tn) : '—' ?></b><small>95% range <?= $tn ? $pct($tlo) . ' – ' . $pct($thi) : '—' ?></small></div>
  <div class="card">real break-even<b><?= $pct($tbe) ?></b><small>incl. MTG1 cost (simple: <?= $pct($breakEven) ?>)</small></div>
  <div class="card">verdict<b style="font-size:16px"><?= !$tn ? '—' : ($tlo > $tbe ? 'edge' : ($thi < $tbe ? 'losing' : 'inconclusive')) ?></b><small>whole selection</small></div>
</div>

<h3><?= $h($dims[$dim][0]) ?></h3>
<table>
<tr><th class="k"><?= $h($dims[$dim][0]) ?></th><th>signals</th><th>resolved</th><th>wins</th><th>losses</th><th>not formed</th><th>win rate</th><th>95% range</th>
    <th>win rate vs break-even (red line)</th><th class="k">verdict</th></tr>
<?php foreach ($rows as $r): ?>
<tr>
  <td class="k"><?= $h($r['k']) ?></td><td><?= $h($r['total']) ?></td><td><?= $h($r['n']) ?></td><td><?= $h($r['w']) ?></td><td><?= $h($r['l']) ?></td>
  <td><?= $h($r['s']) ?> <span class="na">(<?= $r['total'] ? round(100 * $r['s'] / $r['total']) : 0 ?>%)</span></td>
  <td><b><?= $pct($r['rate']) ?></b></td>
  <td><?= $r['n'] ? $pct($r['lo']) . ' – ' . $pct($r['hi']) : '—' ?></td>
  <td style="text-align:left"><span class="bar"><?php if ($r['n']): ?><i style="left:<?= round(100 * $r['lo'], 1) ?>%;width:<?= max(1, round(100 * ($r['hi'] - $r['lo']), 1)) ?>%"></i><?php endif; ?><u style="left:<?= round(100 * $r['be'], 1) ?>%"></u></span></td>
  <td class="k <?= $r['vc'] ?>"><?= $h($r['v']) ?></td>
</tr>
<?php endforeach; if (!$rows): ?><tr><td class="k" colspan="10">No signals for this selection.</td></tr><?php endif; ?>
</table>
<div class="sub" style="margin-top:6px">The blue bar is the 95% range of the true win rate; the red line is break-even. "edge" only appears when the whole bar is right of the line.</div>

<h3>How are the wins achieved? (Direct vs MTG1)</h3>
<?php if ($mixErr): ?><div class="note">SQL error: <?= $h($mixErr) ?> — run <code>add_win_type_column.sql</code> first.</div>
<?php elseif ($mix): $mt = $md + $mm + $ml + $mu; ?>
<div>
  <div class="card">Direct wins<b><?= $h($md) ?></b><small>won on the 1st trade candle</small></div>
  <div class="card">MTG1 wins<b><?= $h($mm) ?></b><small>needed the 2nd attempt</small></div>
  <div class="card">MTG1 share of wins<b><?= ($md + $mm) ? $pct($mm / ($md + $mm)) : '—' ?></b><small>how much the 2nd attempt matters</small></div>
  <div class="card">win rate if MTG1 = loss<b><?= $mt ? $pct($md / $mt) : '—' ?></b><small>Direct-only, vs <?= $mt ? $pct(($md + $mm + $mu) / $mt) : '—' ?> with MTG1</small></div>
</div>
<table><tr><th>Year</th><th>Direct</th><th>MTG1</th><th>win type unknown</th><th>Losses</th><th>win rate</th><th>Direct-only win rate</th><th>MTG1 share of wins</th></tr>
<?php foreach ($mix as $m): $d = (int)$m['d']; $g = (int)$m['m']; $u = (int)$m['u']; $l = (int)$m['l']; $t = $d + $g + $u + $l; ?>
<tr><td><?= $h($m['y']) ?></td><td><?= $d ?></td><td><?= $g ?></td><td><?= $u ?></td><td><?= $l ?></td>
    <td><?= $t ? $pct(($d + $g + $u) / $t) : '—' ?></td><td><?= $t ? $pct($d / $t) : '—' ?></td><td><?= ($d + $g) ? $pct($g / ($d + $g)) : '—' ?></td></tr>
<?php endforeach; ?></table>
<div class="sub" style="margin-top:6px">If the Direct-only win rate is below break-even while the full win rate is above it, the strategy depends on the martingale second attempt.</div>
<?php else: ?><div class="note">No win/loss outcome rows for this selection.</div><?php endif; ?>
<?php $conn->close(); ?>
</body></html>

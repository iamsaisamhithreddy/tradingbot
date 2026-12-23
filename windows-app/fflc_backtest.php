<?php
/**
 * FFLC backtest — replays every saved setup from prediction_trade_data over that day's
 * 5-minute CSV with the SAME engine the live alerts use, and reports what would have happened.
 *
 * Put this file in the SAME folder as price_track_send_alerts.php and db.php.
 * Open:  https://tradeedify.in/<that folder>/fflc_backtest.php?key=YOUR_BACKTEST_KEY
 * Options (in the form on the page): date range, pair, candles needed (3 or 4), payout %.
 */

declare(strict_types=1);
date_default_timezone_set('Asia/Kolkata');

// ===== CHANGE THIS =====
const BACKTEST_KEY = 'change_this_backtest_key';
const NEWS_TZ = 'Asia/Kolkata';        // timezone economic_events.event_time is stored in
// =======================

if (!hash_equals(BACKTEST_KEY, (string)($_GET['key'] ?? ''))) { http_response_code(403); exit('Forbidden'); }

define('FFLC_TEST', true);
require __DIR__ . '/price_track_send_alerts.php';   // engine functions only
require_once __DIR__ . '/db.php';                    // $conn
@set_time_limit(300);

/* ------------------------------ inputs ------------------------------ */
$to     = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d');
$from   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime('-60 days'));
$pairF  = norm_pair((string)($_GET['pair'] ?? ''));
$needN  = in_array((int)($_GET['need'] ?? 3), [2, 3, 4, 5], true) ? (int)$_GET['need'] : 3;
$hoursF = ($_GET['hours'] ?? 'in') === 'all' ? 'all' : 'in';   // 'in' = same as live: only setups saved 12:30–21:30
$payout = max(50, min(100, (int)($_GET['payout'] ?? 85))) / 100;
$GLOBALS['FFLC_MIN_RUN'] = $needN;

$datasetDir = first_existing_dir(dataset_dirs());
if (!$datasetDir) exit('dataset/dataset folder not found — edit dataset_dirs() in price_track_send_alerts.php');

/* ------------------------------ data ------------------------------ */
$setups = [];
$sql = "SELECT raw_trade_id, pair_name, price_target, trade_direction,
               signal_generation_ist AS setup_ist
        FROM prediction_trade_data
        WHERE signal_generation_ist >= CONCAT(?, ' 00:00:00')
          AND signal_generation_ist <  DATE_ADD(CONCAT(?, ' 00:00:00'), INTERVAL 1 DAY)
        ORDER BY signal_generation_ist ASC";
$stmt = $conn->prepare($sql);
$stmt->bind_param('ss', $from, $to);
$stmt->execute();
$stmt->store_result();
$stmt->bind_result($rid, $pn, $pt, $td, $sist);
while ($stmt->fetch()) {
    $dir = strtoupper(trim((string)$td));
    $dir = in_array($dir, ['UP', 'BUY', 'CALL'], true) ? 'UP' : (in_array($dir, ['DOWN', 'SELL', 'PUT'], true) ? 'DOWN' : '');
    if ($dir === '' || (float)$pt <= 0) continue;
    if ($pairF && norm_pair((string)$pn) !== $pairF) continue;
    $sts = strtotime((string)$sist) ?: 0;
    if ($hoursF === 'in' && $sts && !in_trade_window($sts)) continue;
    $setups[] = ['id' => (string)$rid, 'pair' => trim((string)$pn), 'dir' => $dir, 'level' => (float)$pt, 'setup_ts' => strtotime((string)$sist) ?: 0];
}
$stmt->close();

// news (impact 2/3) in range, for the "news nearby" flag
$news = [];
$nTz = new DateTimeZone(NEWS_TZ);
$res = $conn->query("SELECT event_time, impact, event_name FROM economic_events
                     WHERE event_time BETWEEN '" . $conn->real_escape_string($from) . " 00:00:00' AND '" . $conn->real_escape_string($to) . " 23:59:59'
                       AND impact IN ('2','3','High','Medium','high','medium')");
if ($res) {
    while ($r = $res->fetch_assoc()) {
        try { $news[] = ['ts' => (new DateTime($r['event_time'], $nTz))->getTimestamp(), 'stars' => in_array(strtolower((string)$r['impact']), ['3', 'high'], true) ? 3 : 2, 'name' => $r['event_name']]; } catch (Throwable $e) {}
    }
    $res->free();
}

/* ------------------------------ replay ------------------------------ */
function session_of(int $ts): string {
    $h = (int)date('G', $ts) + ((int)date('i', $ts)) / 60;
    if ($h >= 17.5 && $h < 21.5) return 'London + NY overlap';
    if ($h >= 12.5 && $h < 17.5) return 'London';
    if ($h >= 21.5 || $h < 2.5) return 'New York';
    return 'Asia';
}

$rows = [];
$candleCache = [];
foreach ($setups as $tr) {
    $day = date('Y-m-d', $tr['setup_ts']);
    $key = norm_pair($tr['pair']) . '|' . $day;
    if (!isset($candleCache[$key])) {
        $candleCache[$key] = load_candles($datasetDir, $tr['pair'], strtotime("$day 23:59:59"));
    }
    $candles = $candleCache[$key];
    $dayEnd = strtotime("$day 23:59:59");
    $s = new_state();
    $take = null; $res1 = null; $mtg = null; $early = 0; $readyish = 0;
    foreach ($candles as $c) {
        if ($c['t'] < $tr['setup_ts'] || $c['t'] > $dayEnd) continue;
        foreach (on_candle_closed($s, $tr, $c) as $ev) {
            if ($ev['type'] === 'take') $take = $ev;
            if ($ev['type'] === 'early_touch') $early++;
            if (in_array($ev['type'], ['win', 'loss'], true)) $res1 = $ev['type'];
            if (in_array($ev['type'], ['mtg_win', 'mtg_loss'], true)) $mtg = $ev['type'];
        }
        if ($s['done'] && $res1 && ($res1 === 'win' || $mtg)) break;
    }
    $row = [
        'id' => $tr['id'], 'pair' => $tr['pair'], 'dir' => $tr['dir'], 'level' => $tr['level'],
        'setup_ts' => $tr['setup_ts'], 'resets' => $s['resets'] ?? 0, 'no_data' => !$candles,
        'traded' => (bool)$take, 'result' => $res1, 'mtg' => $mtg,
    ];
    if ($take) {
        $tts = $take['candle']['t'] + CANDLE_SECONDS;
        $nearNews = false;
        foreach ($news as $n) { if ($n['ts'] >= $tts - 40 * 60 && $n['ts'] <= $tts + 5 * 60) { $nearNews = true; break; } }
        $row += [
            'trade_ts' => $tts, 'run' => $take['run'],
            'small_wick' => !empty($take['checks']['small_wick']), 'immediate' => !empty($take['checks']['immediate']),
            'monday' => (int)date('N', $tts) === 1, 'before1230' => date('H:i', $tts) < '12:30', 'inhours' => in_trade_window($tts) && in_trade_window($tr['setup_ts']),
            'session' => session_of($tts), 'weekday' => date('l', $tts), 'news' => $nearNews,
        ];
    }
    $rows[] = $row;
}

/* ------------------------------ stats ------------------------------ */
$traded = array_values(array_filter($rows, fn($r) => $r['traded'] && $r['result'] && ($hoursF === 'all' || $r['inhours'])));
function bt_stat(array $list, float $payout): array {
    $n = count($list);
    $w = count(array_filter($list, fn($r) => $r['result'] === 'win'));
    $wm = count(array_filter($list, fn($r) => $r['result'] === 'win' || $r['mtg'] === 'mtg_win'));
    // P&L in stake units: no martingale; and MTG1 with stake sized to recover (1+p)/p
    $pl = $w * $payout - ($n - $w);
    $m = (1 + $payout) / $payout;
    $plm = 0.0;
    foreach ($list as $r) {
        if ($r['result'] === 'win') $plm += $payout;
        elseif ($r['mtg'] === 'mtg_win') $plm += -1 + $m * $payout;
        elseif ($r['mtg'] === 'mtg_loss') $plm += -1 - $m;
        else $plm += -1;   // loss with no MTG candle data
    }
    return ['n' => $n, 'wr' => $n ? $w / $n : 0, 'wrm' => $n ? $wm / $n : 0, 'pl' => $pl, 'plm' => $plm];
}
function group_by(array $list, callable $key): array {
    $g = [];
    foreach ($list as $r) $g[$key($r)][] = $r;
    ksort($g);
    return $g;
}
$all = bt_stat($traded, $payout);
$breakeven = 1 / (1 + $payout);

$groups = [
    'Pair'             => group_by($traded, fn($r) => $r['pair']),
    'Session (IST)'    => group_by($traded, fn($r) => $r['session']),
    'Weekday'          => group_by($traded, fn($r) => date('N', $r['trade_ts']) . ' ' . $r['weekday']),
    'Direction'        => group_by($traded, fn($r) => $r['dir']),
    'Break candle wick'=> group_by($traded, fn($r) => $r['small_wick'] ? 'Small / no wick' : 'Wick OK'),
    'Candles since setup' => group_by($traded, fn($r) => $r['immediate'] ? 'Immediate (under 6)' : '6 or more'),
    '2/3★ news within 40 min before' => group_by($traded, fn($r) => $r['news'] ? 'News nearby' : 'No news'),
    'Trading hours (' . TRADE_START_HM . '–' . TRADE_END_HM . ' IST)' => group_by($traded, fn($r) => $r['inhours'] ? 'Inside hours (alerted live)' : 'Outside hours (skipped live)'),
    'Resets before the trade' => group_by($traded, fn($r) => $r['resets'] ? ($r['resets'] . ' reset' . ($r['resets'] > 1 ? 's' : '')) : 'No reset'),
];

// "what if you followed every rule" = skip small wick, immediate, news, outside trading hours
$strict = array_values(array_filter($traded, fn($r) => !$r['small_wick'] && !$r['immediate'] && !$r['news'] && $r['inhours']));
$strictS = bt_stat($strict, $payout);

$noTrade = count(array_filter($rows, fn($r) => !$r['traded'] && !$r['no_data']));
$noData  = count(array_filter($rows, fn($r) => $r['no_data']));

/* ------------------------------ page ------------------------------ */
function pct(float $v): string { return number_format($v * 100, 1) . '%'; }
function units(float $v): string { return ($v >= 0 ? '+' : '') . number_format($v, 1); }
function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function bar(float $wr, float $be): string {
    $cls = $wr >= $be ? 'good' : 'bad';
    return '<span class="bar"><span class="fill ' . $cls . '" style="width:' . round($wr * 100) . '%"></span><span class="be" style="left:' . round($be * 100) . '%"></span></span>';
}
$q = fn(array $over) => '?' . http_build_query(array_merge(['key' => $_GET['key'], 'from' => $from, 'to' => $to, 'pair' => $pairF, 'need' => $needN, 'payout' => (int)round($payout * 100)], $over));
?>
<!DOCTYPE html>
<html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>FFLC backtest</title>
<style>
  :root { --ink:#0d1524; --surface:#141f33; --line:#22314a; --text:#e6ecf5; --muted:#8394ae; --good:#22c55e; --bad:#f0524f; --amber:#f5a524; }
  * { box-sizing: border-box; }
  body { margin: 0; background: var(--ink); color: var(--text); font: 14px/1.5 "Segoe UI", system-ui, sans-serif; font-variant-numeric: tabular-nums; }
  .wrap { max-width: 1100px; margin: 0 auto; padding: 24px 20px 60px; }
  h1 { font-size: 24px; margin: 0 0 4px; font-weight: 600; }
  h2 { font-size: 16px; margin: 28px 0 10px; font-weight: 600; }
  .sub { color: var(--muted); margin: 0 0 18px; }
  form { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; background: var(--surface); border: 1px solid var(--line); border-radius: 12px; padding: 14px; }
  label { font-size: 12px; color: var(--muted); display: flex; flex-direction: column; gap: 4px; }
  input, select { background: var(--ink); color: var(--text); border: 1px solid var(--line); border-radius: 7px; padding: 7px 9px; font: inherit; }
  button { background: #2563eb; color: #fff; border: 0; border-radius: 7px; padding: 8px 16px; font: inherit; cursor: pointer; }
  .cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px; margin-top: 18px; }
  .card { background: var(--surface); border: 1px solid var(--line); border-radius: 12px; padding: 12px 14px; }
  .card .k { font-size: 12px; color: var(--muted); }
  .card .v { font-size: 26px; font-weight: 600; margin-top: 2px; }
  .card .s { font-size: 12px; color: var(--muted); }
  .good { color: var(--good); } .bad { color: var(--bad); }
  table.g { table-layout: fixed; }
  table.g th:nth-child(1) { width: 30%; } table.g th:nth-child(2) { width: 10%; } table.g th:nth-child(3) { width: 24%; }
  table.g th:nth-child(4), table.g th:nth-child(5), table.g th:nth-child(6) { width: 12%; }
  table { width: 100%; border-collapse: collapse; background: var(--surface); border: 1px solid var(--line); border-radius: 12px; overflow: hidden; }
  th, td { padding: 8px 12px; text-align: left; border-bottom: 1px solid var(--line); }
  th { font-size: 12px; color: var(--muted); font-weight: 600; }
  td.n { text-align: right; }
  tr:last-child td { border-bottom: 0; }
  .bar { position: relative; display: inline-block; width: 140px; height: 8px; background: #1d2a42; border-radius: 4px; vertical-align: middle; }
  .bar .fill { position: absolute; left: 0; top: 0; bottom: 0; border-radius: 4px; }
  .bar .fill.good { background: var(--good); } .bar .fill.bad { background: var(--bad); }
  .bar .be { position: absolute; top: -3px; bottom: -3px; width: 2px; background: var(--amber); }
  .note { color: var(--muted); font-size: 12.5px; margin-top: 8px; }
  .strict { border-color: #1f5c3e; }
  details { margin-top: 18px; }
  summary { cursor: pointer; color: var(--muted); }
  .tag { font-size: 11px; padding: 1px 6px; border-radius: 4px; background: #2a2210; color: #fde68a; margin-right: 4px; }
</style></head>
<body><div class="wrap">
  <h1>FFLC backtest</h1>
  <p class="sub">Every saved setup replayed on its day's 5-minute candles with the live alert engine's exact rules.</p>

  <form method="get">
    <input type="hidden" name="key" value="<?= e($_GET['key']) ?>">
    <label>From <input type="date" name="from" value="<?= e($from) ?>"></label>
    <label>To <input type="date" name="to" value="<?= e($to) ?>"></label>
    <label>Pair <input name="pair" value="<?= e($pairF) ?>" placeholder="All pairs" size="9"></label>
    <label>Candles needed at break
      <select name="need"><?php foreach ([2, 3, 4, 5] as $n): ?><option value="<?= $n ?>" <?= $n === $needN ? 'selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select></label>
    <label>Broker payout % <input type="number" name="payout" min="50" max="100" value="<?= (int)round($payout * 100) ?>" style="width:80px"></label>
    <label>Setups
      <select name="hours">
        <option value="in" <?= $hoursF === 'in' ? 'selected' : '' ?>>Trading hours only (<?= TRADE_START_HM ?>–<?= TRADE_END_HM ?>), same as live</option>
        <option value="all" <?= $hoursF === 'all' ? 'selected' : '' ?>>All day (to compare)</option>
      </select></label>
    <button type="submit">Run backtest</button>
  </form>

  <div class="cards">
    <div class="card"><div class="k">Setups in range</div><div class="v"><?= count($rows) ?></div>
      <div class="s"><?= count($traded) ?> traded · <?= $noTrade ?> never broke · <?= $noData ?> no candle file</div></div>
    <div class="card"><div class="k">Win rate, first entry</div><div class="v <?= $all['wr'] >= $breakeven ? 'good' : 'bad' ?>"><?= pct($all['wr']) ?></div>
      <div class="s">Break-even at <?= (int)round($payout * 100) ?>% payout: <?= pct($breakeven) ?></div></div>
    <div class="card"><div class="k">Win rate incl. MTG1</div><div class="v"><?= pct($all['wrm']) ?></div><div class="s">Won on entry or on the martingale step</div></div>
    <div class="card"><div class="k">Result, flat stake</div><div class="v <?= $all['pl'] >= 0 ? 'good' : 'bad' ?>"><?= units($all['pl']) ?></div><div class="s">Stake units, no martingale</div></div>
    <div class="card"><div class="k">Result with MTG1</div><div class="v <?= $all['plm'] >= 0 ? 'good' : 'bad' ?>"><?= units($all['plm']) ?></div><div class="s">MTG1 stake <?= number_format((1 + $payout) / $payout, 2) ?>× to recover</div></div>
    <div class="card strict"><div class="k">Following every rule</div><div class="v <?= $strictS['wr'] >= $breakeven ? 'good' : 'bad' ?>"><?= pct($strictS['wr']) ?></div>
      <div class="s"><?= $strictS['n'] ?> trades, <?= units($strictS['pl']) ?> units. Skips small wick, immediate, news, outside trading hours</div></div>
  </div>
  <p class="note">The amber line on each bar is the break-even win rate for your payout. Small groups (under ~20 trades) are noise, so don't change rules on them.</p>

  <?php foreach ($groups as $title => $g): if (!$g) continue; ?>
    <h2><?= e($title) ?></h2>
    <table class="g"><tr><th>Group</th><th class="n">Trades</th><th>Win rate (first entry)</th><th class="n">Win rate</th><th class="n">Incl. MTG1</th><th class="n">Units</th></tr>
    <?php foreach ($g as $name => $list): $st = bt_stat($list, $payout); ?>
      <tr><td><?= e(preg_replace('/^\d /', '', (string)$name)) ?></td><td class="n"><?= $st['n'] ?></td><td><?= bar($st['wr'], $breakeven) ?></td>
        <td class="n <?= $st['wr'] >= $breakeven ? 'good' : 'bad' ?>"><?= pct($st['wr']) ?></td><td class="n"><?= pct($st['wrm']) ?></td>
        <td class="n <?= $st['pl'] >= 0 ? 'good' : 'bad' ?>"><?= units($st['pl']) ?></td></tr>
    <?php endforeach; ?></table>
  <?php endforeach; ?>

  <h2>Compare candle rules</h2>
  <p class="note">
    <?php foreach ([2, 3, 4, 5] as $n): ?>
      <a style="color:#93c5fd;margin-right:14px" href="<?= e($q(['need' => $n])) ?>">Run with <?= $n ?> candles<?= $n === $needN ? ' (current)' : '' ?></a>
    <?php endforeach; ?>
  </p>

  <details><summary>All <?= count($rows) ?> setups</summary>
    <table style="margin-top:10px"><tr><th>Setup (IST)</th><th>Pair</th><th>Dir</th><th>Level</th><th>Entry</th><th>Result</th><th>Notes</th></tr>
    <?php foreach (array_reverse($rows) as $r): ?>
      <tr><td><?= date('D d M H:i', $r['setup_ts']) ?></td><td><?= e($r['pair']) ?></td><td><?= e($r['dir']) ?></td><td><?= e(fmt_price($r['pair'], $r['level'])) ?></td>
        <td><?= !empty($r['trade_ts']) ? date('H:i', $r['trade_ts']) : '—' ?></td>
        <td class="<?= $r['result'] === 'win' || $r['mtg'] === 'mtg_win' ? 'good' : ($r['result'] ? 'bad' : '') ?>">
          <?= $r['no_data'] ? 'No candle file' : (!$r['traded'] ? 'Never broke' : ($r['result'] === 'win' ? 'Win' : ($r['mtg'] === 'mtg_win' ? 'MTG1 win' : ($r['mtg'] === 'mtg_loss' ? 'MTG1 loss' : 'Loss')))) ?></td>
        <td><?php if (!empty($r['traded'])): ?>
          <?= $r['small_wick'] ? '<span class="tag">small wick</span>' : '' ?><?= $r['immediate'] ? '<span class="tag">immediate</span>' : '' ?>
          <?= $r['news'] ? '<span class="tag">news</span>' : '' ?><?= $r['monday'] ? '<span class="tag">Monday</span>' : '' ?>
          <?= !$r['inhours'] ? '<span class="tag">outside hours</span>' : '' ?><?= $r['resets'] ? '<span class="tag">' . $r['resets'] . ' reset</span>' : '' ?>
        <?php endif; ?></td></tr>
    <?php endforeach; ?></table>
  </details>
</div></body></html>
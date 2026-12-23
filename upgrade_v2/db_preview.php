<?php
// =============================================================================
// UPGRADE V2 — DB PREVIEW (shows EXACTLY what backfill.php commit=1 would insert)
//   NOTHING IS WRITTEN. The only DB access (optional news=1) is a read-only SELECT.
//   db_preview.php?start=2026-01-01&end=2026-01-31&pairs=USDJPY&run=1
// All times are IST of the historical trading day (CSV Unix time -> IST), never "now".
// =============================================================================
ini_set('display_errors', 1);
error_reporting(E_ALL);
ini_set('memory_limit', '128M');
set_time_limit(120);

$cfg = require __DIR__ . '/config.php';
require_once __DIR__ . '/source.php';
require_once __DIR__ . '/engine.php';

$start = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['start'] ?? '') ? $_GET['start'] : date('Y-m-d', strtotime('-7 days'));
$end   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['end'] ?? '')   ? $_GET['end']   : date('Y-m-d', strtotime('yesterday'));
$pairs = isset($_GET['pairs']) && $_GET['pairs'] !== ''
    ? array_values(array_intersect(array_map('trim', explode(',', strtoupper($_GET['pairs']))), $cfg['pairs']))
    : ['USDJPY'];
$useNews = ($_GET['news'] ?? '') === '1';
$only    = $_GET['only'] ?? '';                       // optional filter: win|loss|setup_not_formed
$MAX_FETCH = 150;

$conn = null;
if ($useNews) { require dirname(__DIR__) . '/db.php'; mysqli_report(MYSQLI_REPORT_OFF); }

function news_for($conn, string $date): array
{
    if (!$conn) return [];
    $st = $conn->prepare("SELECT impact, event_date, event_time FROM economic_events WHERE event_date = ?");
    $ist = new DateTimeZone('Asia/Kolkata');
    $st->bind_param('s', $date);
    $st->execute();
    $st->bind_result($impact, $evDate, $evTime);
    $out = [];
    while ($st->fetch()) {
        $raw = trim((string)$evTime);                                  // TIME-only (<= 8 chars) belongs to event_date, like the old evaluator
        $str = (strlen($raw) <= 8) ? $evDate . ' ' . $raw : $raw;
        try { $out[] = ['impact' => (int)$impact, 'time' => (new DateTime($str, $ist))->getTimestamp()]; }
        catch (Exception $e) {}
    }
    $st->close();
    return $out;
}

$rows = []; $stats = ['files' => 0, 'valid' => 0, 'win' => 0, 'loss' => 0, 'setup_not_formed' => 0, 'pending' => 0];
$error = null; $fetched = 0; $stoppedAt = null; $badDate = 0;
$ist = new DateTimeZone('Asia/Kolkata');

if (isset($_GET['run'])) {
    try {
        for ($d = new DateTime($start, $ist), $e = new DateTime($end, $ist); $d <= $e; $d->modify('+1 day')) {
            $date = $d->format('Y-m-d');
            if ($cfg['skip_weekends'] && (int)$d->format('N') >= 6) continue;
            $news = news_for($conn, $date);
            foreach ($pairs as $pair) {
                if ($fetched >= $MAX_FETCH) { $stoppedAt = $date; break 2; }
                $f = acquire_day_file($cfg, $pair, $date);
                $fetched++;
                if (!$f) continue;
                try { $candles = read_day_candles($f['path'], $date); } finally { release_day_file($f); }
                $stats['files']++;
                if (count($candles) < 5) continue;
                $r = scan_day($cfg, $pair, $date, $candles, $news, $date < date('Y-m-d'));
                foreach ($r['signals'] as $s) {
                    $stats['valid']++; $stats[$s['eval']['result']]++;
                    $v = db_values($cfg, $s, $date);
                    // sanity: every timestamp must belong to the trading day itself
                    foreach (['signal_generation_ist', 'signal_evaluation'] as $k) if (substr($v['prediction'][$k], 0, 10) !== $date) $badDate++;
                    if ($only === '' || $only === $s['eval']['result']) $rows[] = ['date' => $date, 'v' => $v];
                }
            }
        }
    } catch (Throwable $ex) { $error = $ex->getMessage(); }
}
$h = fn($x) => htmlspecialchars((string)$x);
?><!doctype html>
<html><head><meta charset="utf-8"><title>Upgrade V2 DB Preview</title>
<style>
body{font:14px Arial;margin:24px;background:#fafafa;color:#222}
form{margin-bottom:16px} input,select{padding:6px;margin-right:8px} button{padding:7px 14px}
table{border-collapse:collapse;width:100%;background:#fff;margin-bottom:24px} th,td{border:1px solid #ddd;padding:5px 7px;text-align:left;font-size:12px;vertical-align:top}
th{background:#222;color:#fff} .win{background:#e6f6e6} .loss{background:#fde8e8} .setup_not_formed{background:#f1f1f1} .pending{background:#fff7dd}
.k{display:inline-block;margin-right:18px}.err{color:#b00;font-weight:bold}.note{background:#fff3cd;border:1px solid #e6d28a;padding:8px 10px;margin:10px 0;font-size:13px}
.mono{font-family:Consolas,monospace}
</style></head><body>
<h2>Upgrade V2 — DB preview (NOTHING is inserted)</h2>
<form>
  Start <input type="date" name="start" value="<?= $h($start) ?>">
  End <input type="date" name="end" value="<?= $h($end) ?>">
  Pairs <input name="pairs" size="30" value="<?= $h(implode(',', $pairs)) ?>">
  Show <select name="only"><?php foreach (['' => 'all', 'win' => 'win', 'loss' => 'loss', 'setup_not_formed' => 'setup_not_formed'] as $k => $lbl): ?>
    <option value="<?= $h($k) ?>" <?= $only === $k ? 'selected' : '' ?>><?= $h($lbl) ?></option><?php endforeach; ?></select>
  <label><input type="checkbox" name="news" value="1" <?= $useNews ? 'checked' : '' ?>> use news (read DB)</label>
  <button name="run" value="1">Preview</button>
</form>
<div class="note">
  CSV times are Unix; they are converted to <b>IST</b> before signal generation and evaluation.
  <b>signal_generation_ist</b> and <b>signal_evaluation</b> are the historical IST date/time of that trading day, not today.
  <b>signal_evaluation</b> = when the result was decided (see "signal_evaluation from"). The <b>raw_trade_id</b> is assigned by MySQL when
  raw_trade_data is inserted first. <b>raw_trade_data.signal_generation_ist</b> is IST too.
</div>
<?php if (isset($_GET['run'])): ?>
  <?php if ($error): ?><p class="err"><?= $h($error) ?></p><?php endif; ?>
  <p>
    <?php foreach ($stats as $k => $n): ?><span class="k"><b><?= $h($k) ?></b> <?= (int)$n ?></span><?php endforeach; ?>
    <span class="k"><b>timestamps not on the trading day</b> <?= (int)$badDate ?></span>
  </p>
  <?php if ($stoppedAt): ?><p class="err">Stopped at <?= $h($stoppedAt) ?> (max <?= $MAX_FETCH ?> files per page). Re-run from that date.</p><?php endif; ?>

  <h3>prediction_trade_data — <?= count($rows) ?> row(s) that would be inserted</h3>
  <table>
    <tr><th>raw_trade_id</th><th>pair_name</th><th>price_target</th><th>trade_direction</th><th>sent_status</th><th>trade_result</th>
        <th>reason</th><th>signal_generation_ist</th><th>signal_evaluation</th><th>signal_evaluation from</th><th>raw_trade_data.signal_generation_ist</th></tr>
    <?php foreach ($rows as $r): $p = $r['v']['prediction']; ?>
      <tr class="<?= $h($p['trade_result']) ?>">
        <td>auto</td>
        <td><?= $h($p['pair_name']) ?></td>
        <td class="mono"><?= number_format($p['price_target'], 5, '.', '') ?></td>
        <td><?= $h($p['trade_direction']) ?></td>
        <td><?= (int)$p['sent_status'] ?></td>
        <td><?= $h($p['trade_result']) ?></td>
        <td><?= $h($p['reason']) ?></td>
        <td class="mono"><?= $h($p['signal_generation_ist']) ?></td>
        <td class="mono"><b><?= $h($p['signal_evaluation']) ?></b></td>
        <td><?= $h($r['v']['signal_evaluation_source']) ?></td>
        <td class="mono"><?= $h($r['v']['raw_signal_generation_ist']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>

  <?php $oc = array_filter($rows, fn($r) => $r['v']['outcome'] !== null); ?>
  <h3>trade_outcome_details — <?= count($oc) ?> row(s) (wins and losses only)</h3>
  <table>
    <tr><th>raw_trade_id</th><th>pair_name</th><th>trade_result</th><th>win_type</th><th>signal_evaluation</th><th>win_loss_price</th></tr>
    <?php foreach ($oc as $r): $o = $r['v']['outcome']; ?>
      <tr class="<?= $h($o['trade_result']) ?>">
        <td>auto</td><td><?= $h($r['v']['prediction']['pair_name']) ?></td><td><?= $h($o['trade_result']) ?></td><td><?= $h($o['win_type'] ?? '-') ?></td>
        <td class="mono"><?= $h($o['signal_evaluation']) ?></td><td class="mono"><?= number_format($o['win_loss_price'], 5, '.', '') ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
<?php endif; ?>
</body></html>

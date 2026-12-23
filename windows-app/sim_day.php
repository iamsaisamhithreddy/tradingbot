<?php
/**
 * sim_day.php: one past day's FFLC signals for the app's simulator ("time travel")
 * URL : https://tradeedify.in/windows-app/sim_day.php?key=APP_KEY&date=2026-10-19
 *
 * Replays every setup saved that day (12:30–21:30 IST) with the live engine's exact rules
 * (price_track_send_alerts.php is found automatically) and returns only the TAKE signals,
 * plus that day's news from your economic_events table.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require __DIR__ . '/config.php';
require __DIR__ . '/history.php';
tdfy_check_app_key();

function out(array $d): void { echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

$date = (string)($_GET['date'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) out(['ok' => false, 'error' => 'Bad date']);

/* ---------- find the alert engine (the folder with price_track_send_alerts.php) ---------- */
$root = dirname(__DIR__);
$engine = null;
foreach (array_merge([$root . '/price_track_send_alerts.php'], glob($root . '/*/price_track_send_alerts.php') ?: [],
                     glob($root . '/*/*/price_track_send_alerts.php') ?: []) as $f) {
    if (is_file($f)) { $engine = $f; break; }
}
if (!$engine) out(['ok' => false, 'error' => 'Alert engine (price_track_send_alerts.php) not found under public_html']);
if (!defined('FFLC_TEST')) define('FFLC_TEST', true);
require $engine;                          // functions + rules only (no alerts are sent)
date_default_timezone_set('Asia/Kolkata');

$datasetDir = first_existing_dir(dataset_dirs());
if (!$datasetDir) {
    foreach ([$root . '/dataset/dataset', dirname($engine) . '/dataset/dataset'] as $d) if (is_dir($d)) { $datasetDir = $d; break; }
}

/** candles for the replay: the day before + the day itself, from the live folder or GitHub history */
function sim_candles(string $pair, string $date): array {
    $p = norm_pair($pair);
    $rows = [];
    foreach ([date('Y-m-d', strtotime("$date -1 day")), $date] as $d) {
        foreach (hist_day($p, $d) as $t => $c) $rows[$t] = ['t' => $t] + $c;
    }
    ksort($rows);
    return array_values($rows);
}

/* ---------- setups saved that day ---------- */
try {
    $db = tdfy_db();
    $st = $db->prepare("SELECT raw_trade_id, pair_name, price_target, trade_direction,
                               signal_generation_ist AS setup_ist
                        FROM prediction_trade_data
                        WHERE signal_generation_ist >= CONCAT(?, ' 00:00:00')
                          AND signal_generation_ist <  DATE_ADD(CONCAT(?, ' 00:00:00'), INTERVAL 1 DAY)
                        ORDER BY signal_generation_ist ASC");
    $st->execute([$date, $date]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    out(['ok' => false, 'error' => 'Database: ' . $e->getMessage()]);
}

$dayEnd = strtotime("$date 23:59:59");
$need = [];                                           // download every needed day file in parallel first (history.php)
foreach ($rows as $r) { $p = norm_pair((string)$r['pair_name']); $need[] = [$p, $date]; $need[] = [$p, date('Y-m-d', strtotime("$date -1 day"))]; }
hist_prefetch($need);
$signals = [];
$cache = [];
$setupsCount = 0;
foreach ($rows as $r) {
    $dir = strtoupper(trim((string)$r['trade_direction']));
    $dir = in_array($dir, ['UP', 'BUY', 'CALL'], true) ? 'UP' : (in_array($dir, ['DOWN', 'SELL', 'PUT'], true) ? 'DOWN' : '');
    $lvl = (float)$r['price_target'];
    $sts = strtotime((string)$r['setup_ist']) ?: 0;
    if ($dir === '' || $lvl <= 0 || !$sts || !in_trade_window($sts)) continue;
    $setupsCount++;
    $tr = ['id' => (string)$r['raw_trade_id'], 'pair' => trim((string)$r['pair_name']), 'dir' => $dir, 'level' => $lvl, 'setup_ts' => $sts];
    $key = norm_pair($tr['pair']);
    if (!isset($cache[$key])) $cache[$key] = sim_candles($tr['pair'], $date);
    $s = new_state();
    $take = null;
    foreach ($cache[$key] as $c) {
        if ($c['t'] < $sts || $c['t'] > $dayEnd) continue;
        foreach (on_candle_closed($s, $tr, $c) as $ev) if ($ev['type'] === 'take') $take = $ev;
        if ($take) break;
    }
    if (!$take) continue;
    $entry = $take['candle']['t'] + CANDLE_SECONDS;
    if (!in_trade_window($entry)) continue;          // live engine skips these too
    $signals[] = [
        'id' => $tr['id'], 'pair' => norm_pair($tr['pair']), 'dir' => $dir, 'level' => $lvl,
        'level_txt' => fmt_price($tr['pair'], $lvl), 'setup_ts' => $sts,
        'break_ts' => $take['candle']['t'], 'entry_ts' => $entry, 'run' => $take['run'],
        'checks' => $take['checks'] ?? null, 'marks' => $s['marks'] ?? [],
    ];
}
usort($signals, fn($a, $b) => $a['entry_ts'] <=> $b['entry_ts']);

/* ---------- that day's news (economic_events) ---------- */
$news = [];
try {
    $tz = new DateTimeZone(EVENTS_TIMEZONE);
    $from = (new DateTime("$date 00:00:00", new DateTimeZone('Asia/Kolkata')))->setTimezone($tz)->format('Y-m-d H:i:s');
    $to   = (new DateTime("$date 23:59:59", new DateTimeZone('Asia/Kolkata')))->setTimezone($tz)->format('Y-m-d H:i:s');
    $st = $db->prepare("SELECT event_name, impact, event_time FROM economic_events WHERE event_time BETWEEN ? AND ? ORDER BY event_time");
    $st->execute([$from, $to]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $n) {
        $v = strtolower(trim((string)$n['impact']));
        $level = in_array($v, ['3', 'high', 'red'], true) ? 'high' : (in_array($v, ['2', 'medium', 'orange'], true) ? 'medium' : 'low');
        $name = (string)$n['event_name'];
        $cur = preg_match('/\b(USD|EUR|GBP|JPY|AUD|CAD|CHF|NZD|CNY)\b/', $name, $m) ? $m[1] : '';
        $news[] = ['ts' => (new DateTime((string)$n['event_time'], $tz))->getTimestamp(), 'name' => $name, 'currency' => $cur, 'level' => $level];
    }
} catch (Throwable $e) { /* news is optional */ }

out(['ok' => true, 'date' => $date, 'setups' => $setupsCount, 'signals' => $signals, 'news' => $news,
     'payout' => defined('PAYOUT') ? PAYOUT : 0.85]);

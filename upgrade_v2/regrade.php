<?php
// =============================================================================
// UPGRADE V2 — REGRADE STORED SIGNALS with the current core.php rules
//
// Why: core.php rules were fixed (Nov 2026):
//   1. a WIN-colour candle closing beyond the level kills the setup, also inside a news cooldown
//   2. once the level is broken, ANY candle that is not the streak colour kills the setup (cooldown or not)
//   3. 1-star news = just wait for that candle to finish; no cooldown, the streak keeps counting
// backfill.php skips signals that are already stored, so stored rows keep the OLD result. This script
// re-evaluates every stored signal from the candle files + economic_events and fixes the ones that changed.
//
// SAFE BY DEFAULT: dry run (prints what would change). Writes only with commit=1.
// Every written change is appended to regrade_log.csv with the OLD values (so it can be reverted).
// A stored row is only touched when its pair, signal time, direction AND target match what the engine
// recomputes from the candles; anything else is reported as "skipped" and left alone.
//
// CLI : php regrade.php start=2016-01-01 end=2026-11-07 [pairs=EURUSD,GBPCHF] [commit=1] [reset=1] [budget=45] [par=20]
// Web : regrade.php?start=2019-01-01&end=2026-11-07&commit=1   (refreshes itself until DONE)
// =============================================================================
ini_set('display_errors', 1);
error_reporting(E_ALL);
ini_set('memory_limit', '256M');
set_time_limit(0);

$cfg = require __DIR__ . '/config.php';
require_once __DIR__ . '/source.php';
require_once __DIR__ . '/engine.php';

$isCli = php_sapi_name() === 'cli';
$args  = $isCli ? (function () { parse_str(implode('&', array_slice($GLOBALS['argv'], 1)), $a); return $a; })() : $_GET;
$commit = ($args['commit'] ?? '0') === '1';
$start  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $args['start'] ?? '') ? $args['start'] : '2019-01-01';
$end    = preg_match('/^\d{4}-\d{2}-\d{2}$/', $args['end'] ?? '') ? $args['end'] : date('Y-m-d', strtotime('yesterday'));
$pairs  = isset($args['pairs']) ? array_values(array_intersect(explode(',', strtoupper($args['pairs'])), $cfg['pairs'])) : $cfg['pairs'];
$budget = max(5, min(110, (int)($args['budget'] ?? 45)));     // seconds of work per page load (keep below the host's timeout)
$par    = max(1, min(20, (int)($args['par'] ?? 20)));           // parallel GitHub downloads per day
$stateFile = __DIR__ . '/regrade_state.json';
$logFile   = __DIR__ . '/regrade_log.csv';
if (!$isCli) { ob_start(); header('Content-Type: text/plain; charset=utf-8'); }

// ---- db (needed even for the dry run: it reads the stored rows + news) -------------------------
require dirname(__DIR__) . '/db.php';           // provides $conn
mysqli_report(MYSQLI_REPORT_OFF);
foreach ([['prediction_trade_data', 'signal_generation_ist'], ['prediction_trade_data', 'reason'], ['trade_outcome_details', 'win_type']] as [$tb, $col]) {
    if ($conn->query("SHOW COLUMNS FROM `$tb` LIKE '$col'")->num_rows === 0) die("Column $tb.$col missing: run the upgrade_v2 SQL files first.\n");
}

// ---- state -------------------------------------------------------------------------------------
$key = md5("$start|$end|" . implode(',', $pairs) . '|' . (int)$commit);
$state = ['key' => $key, 'date' => $start, 'pair' => 0, 'stats' => []];
if (($args['reset'] ?? '0') !== '1' && is_file($stateFile)) {
    $saved = json_decode((string)file_get_contents($stateFile), true);
    if (is_array($saved) && ($saved['key'] ?? '') === $key) $state = $saved;
}
$S =& $state['stats'];
foreach (['days', 'stored', 'same', 'changed', 'repaired_outcome', 'written', 'failed', 'skipped_unmatched', 'skipped_target', 'skipped_pending'] as $k) $S[$k] ??= 0;
$S['moves'] ??= [];
// rows the script cannot match to a recomputed signal are listed here (never changed), so nothing is hidden
$skipFile = __DIR__ . '/regrade_skipped.csv';
if ($state['date'] === $start && $state['pair'] === 0) @unlink($skipFile);
function log_skip(string $file, string $why, string $pair, array $row, string $detail = ''): void
{
    $new = !is_file($file);
    $fh = fopen($file, 'a');
    if ($new) fputcsv($fh, ['why', 'raw_trade_id', 'pair', 'signal_ist', 'direction', 'stored_target', 'stored_result', 'detail']);
    fputcsv($fh, [$why, $row['raw_trade_id'], $pair, $row['sig'], $row['trade_direction'], $row['price_target'], $row['trade_result'], $detail]);
    fclose($fh);
}

function load_news(mysqli $conn, string $date): array          // same as backfill.php
{
    $ist = new DateTimeZone('Asia/Kolkata');
    $st = $conn->prepare("SELECT impact, event_date, event_time FROM economic_events WHERE event_date = ?");
    if (!$st) die("Cannot read economic_events ({$conn->error}).\n");
    $st->bind_param('s', $date);
    $st->execute();
    $st->bind_result($impact, $evDate, $evTime);
    $out = [];
    while ($st->fetch()) {
        $raw = trim((string)$evTime);
        $str = (strlen($raw) <= 8) ? $evDate . ' ' . $raw : $raw;
        try { $out[] = ['impact' => (int)$impact, 'time' => (new DateTime($str, $ist))->getTimestamp()]; } catch (Exception $e) {}
    }
    $st->close();
    return $out;
}

/** stored signals of ALL pairs on one IST day (one query): [PAIR => ['Y-m-d H:i' => [rows]]] */
function load_stored_day(mysqli $conn, string $date): array
{
    $st = $conn->prepare(
        "SELECT REPLACE(p.pair_name, '/', '') AS pr, p.raw_trade_id, p.trade_direction, p.price_target, p.trade_result, p.reason,
                DATE_FORMAT(p.signal_generation_ist, '%Y-%m-%d %H:%i') AS sig, p.signal_evaluation,
                t.raw_trade_id AS t_id, t.trade_result AS t_res, t.win_type, t.signal_evaluation AS t_ev
         FROM prediction_trade_data p LEFT JOIN trade_outcome_details t ON t.raw_trade_id = p.raw_trade_id
         WHERE p.signal_generation_ist >= ? AND p.signal_generation_ist < DATE_ADD(?, INTERVAL 1 DAY)");
    $from = "$date 00:00:00";
    $st->bind_param('ss', $from, $from);
    $st->execute();
    // bind_result (not get_result): works on hosts without the mysqlnd driver
    $st->bind_result($pr, $id, $dir, $tgt, $res, $reason, $sig, $ev, $tId, $tRes, $wt, $tEv);
    $out = [];
    while ($st->fetch()) {
        $out[strtoupper((string)$pr)][$sig][] = ['raw_trade_id' => $id, 'trade_direction' => $dir, 'price_target' => $tgt, 'trade_result' => $res,
                        'reason' => $reason, 'sig' => $sig, 'signal_evaluation' => $ev,
                        't_id' => $tId, 't_res' => $tRes, 'win_type' => $wt, 't_ev' => $tEv];
    }
    $st->close();
    return $out;
}

/**
 * Download the day files of several pairs IN PARALLEL (curl_multi). Returns [PAIR => ['path','temp'] | null (no file)].
 * Current week = the hosting's files (same as acquire_day_file). A failed parallel download falls back to the normal
 * one-by-one acquire_day_file() with its retries, so a flaky connection never silently skips a pair.
 */
function fetch_day_files(array $cfg, string $date, array $pairs, int $par): array
{
    $out = [];
    if (is_local_day($date) || !function_exists('curl_multi_init')) {
        foreach ($pairs as $p) $out[$p] = acquire_day_file($cfg, $p, $date);
        return $out;
    }
    if (!is_dir($cfg['temp_dir'])) @mkdir($cfg['temp_dir'], 0755, true);
    $year = substr($date, 0, 4);
    $retry = [];
    foreach (array_chunk($pairs, max(1, $par)) as $chunk) {
        $mh = curl_multi_init();
        $hs = [];
        foreach ($chunk as $p) {
            $name = "FX_{$p}-{$date}.csv";
            $tmp  = $cfg['temp_dir'] . '/' . $name . '.' . getmypid();
            $fh   = fopen($tmp, 'wb');
            $ch   = curl_init("https://raw.githubusercontent.com/{$cfg['github_owner']}/{$cfg['repo_prefix']}{$year}/{$cfg['branch']}/{$p}/{$name}");
            curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30]);
            curl_multi_add_handle($mh, $ch);
            $hs[] = [$ch, $fh, $p, $tmp];
        }
        do { $stt = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1.0); } while ($running && $stt === CURLM_OK);
        foreach ($hs as [$ch, $fh, $p, $tmp]) {
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_multi_remove_handle($mh, $ch); curl_close($ch); fclose($fh);
            if ($code === 200) { $out[$p] = ['path' => $tmp, 'temp' => true]; continue; }
            @unlink($tmp);
            $retry[] = $p;     // 404 (maybe only in the tradingbot repo) or network error -> acquire_day_file tries both sources
        }
        curl_multi_close($mh);
    }
    foreach ($retry as $p) $out[$p] = acquire_day_file($cfg, $p, $date);   // throws on a real failure -> run stops, position kept
    return $out;
}

function label(?string $result, ?string $wt): string { return strtolower((string)$result) . ($wt ? ' ' . $wt : ''); }

/** UPDATE prediction + replace the outcome row, in one transaction */
function apply_change(mysqli $conn, int $id, array $v): bool
{
    $p = $v['prediction'];
    $conn->begin_transaction();
    $ok = true;
    $st = $conn->prepare("UPDATE prediction_trade_data SET trade_result = ?, reason = ?, signal_evaluation = ? WHERE raw_trade_id = ?");
    $st->bind_param('sssi', $p['trade_result'], $p['reason'], $p['signal_evaluation'], $id);
    $ok = $ok && $st->execute(); $st->close();
    $st = $conn->prepare("DELETE FROM trade_outcome_details WHERE raw_trade_id = ?");
    $st->bind_param('i', $id);
    $ok = $ok && $st->execute(); $st->close();
    if ($ok && $v['outcome'] !== null) {
        $o = $v['outcome'];
        $st = $conn->prepare("INSERT INTO trade_outcome_details (raw_trade_id, pair_name, trade_result, win_type, signal_evaluation, win_loss_price, created_at)
                              VALUES (?, ?, ?, ?, ?, ?, ?)");
        $st->bind_param('issssds', $id, $p['pair_name'], $o['trade_result'], $o['win_type'], $o['signal_evaluation'], $o['win_loss_price'], $o['signal_evaluation']);
        $ok = $st->execute(); $st->close();
    }
    if ($ok) { $conn->commit(); return true; }
    echo "  DB error on #$id: {$conn->error} -> rolled back\n";
    $conn->rollback();
    return false;
}

// ---- main loop ---------------------------------------------------------------------------------
$t0 = time();
$ist = new DateTimeZone('Asia/Kolkata');
$newLog = !is_file($logFile);
$log = $commit ? fopen($logFile, 'a') : null;
if ($log && $newLog) fputcsv($log, ['when', 'raw_trade_id', 'pair', 'signal_ist', 'old_result', 'old_win_type', 'old_signal_evaluation', 'old_reason', 'new_result', 'new_win_type', 'new_signal_evaluation', 'new_reason']);
echo ($commit ? "REGRADE (WRITING)" : "REGRADE DRY RUN (nothing is written; add commit=1)") . "  $start .. $end  pairs=" . count($pairs) . "\n";

while ($state['date'] <= $end) {
    $date = $state['date'];
    $dow = (int)(new DateTime($date, $ist))->format('N');
    if (!($cfg['skip_weekends'] && $dow >= 6)) {
        $news = null;
        $dayRows = load_stored_day($conn, $date);                     // one query for all pairs of the day
        $need = array_values(array_filter(array_slice($pairs, $state['pair']), fn($p) => !empty($dayRows[$p])));
        $files = [];
        if ($need) {
            try { $files = fetch_day_files($cfg, $date, $need, $par); }
            catch (RuntimeException $e) { echo "  STOP: {$e->getMessage()} (position kept, run again)\n"; break; }
        }
        for (; $state['pair'] < count($pairs); $state['pair']++) {
            if (time() - $t0 >= $budget) { foreach ($files as $ff) release_day_file($ff); break 2; }
            $pair = $pairs[$state['pair']];
            $stored = $dayRows[$pair] ?? [];
            if (!$stored) continue;                                   // nothing stored -> nothing to regrade
            $news ??= load_news($conn, $date);
            $f = $files[$pair] ?? null;
            unset($files[$pair]);
            if (!$f) { foreach ($stored as $rows) foreach ($rows as $row) { $S['skipped_unmatched']++; log_skip($skipFile, 'no candle file', $pair, $row); } continue; }
            $candles = read_day_candles($f['path'], $date);
            release_day_file($f);
            $dayComplete = $date < date('Y-m-d');
            $scan = scan_day($cfg, $pair, $date, $candles, $news, $dayComplete);

            $byTime = [];
            foreach ($scan['signals'] as $s) $byTime[(new DateTime('@' . $s['alert_time']))->setTimezone($ist)->format('Y-m-d H:i')] = $s;

            foreach ($stored as $sig => $rows) {
                foreach ($rows as $row) {
                    $S['stored']++;
                    $s = $byTime[$sig] ?? null;
                    if (!$s) { $S['skipped_unmatched']++; log_skip($skipFile, 'no valid setup at this time', $pair, $row); continue; }
                    if (strtoupper((string)$row['trade_direction']) !== $s['direction']) { $S['skipped_unmatched']++; log_skip($skipFile, 'direction differs', $pair, $row, 'engine: ' . $s['direction']); continue; }
                    if (abs((float)$row['price_target'] - $s['target']) > 0.000011) { $S['skipped_target']++; log_skip($skipFile, 'target differs', $pair, $row, 'engine: ' . $s['target']); continue; }   // DECIMAL(10,5) rounding
                    if ($s['eval']['result'] === 'pending') { $S['skipped_pending']++; continue; }

                    $v = db_values($cfg, $s, $date);
                    $newWt = $v['outcome']['win_type'] ?? null;
                    $oldLabel = label($row['trade_result'], $row['win_type']);
                    $newLabel = label($v['prediction']['trade_result'], $newWt);
                    // outcome row must exist exactly for win/loss and agree with the prediction row
                    $o = $v['outcome'];
                    $outcomeOk = $o === null
                        ? $row['t_id'] === null
                        : ($row['t_id'] !== null && strtolower((string)$row['t_res']) === $o['trade_result']
                           && (string)$row['win_type'] === (string)$o['win_type'] && (string)$row['t_ev'] === $o['signal_evaluation']);
                    $sameResult = $oldLabel === $newLabel && (string)$row['signal_evaluation'] === $v['prediction']['signal_evaluation'];
                    if ($sameResult && $outcomeOk) { $S['same']++; continue; }

                    $S['changed']++;
                    if ($sameResult) { $S['repaired_outcome']++; $newLabel .= ' (outcome row repaired)'; }
                    $mv = "$oldLabel -> $newLabel";
                    $S['moves'][$mv] = ($S['moves'][$mv] ?? 0) + 1;
                    printf("  #%-7s %s %s  %-18s -> %-18s (%s)\n", $row['raw_trade_id'], $pair, $sig, $oldLabel, $newLabel, $s['eval']['reason']);
                    if ($commit) {
                        if (apply_change($conn, (int)$row['raw_trade_id'], $v)) {
                            $S['written']++;
                            fputcsv($log, [date('c'), $row['raw_trade_id'], $pair, $sig, $row['trade_result'], $row['win_type'], $row['signal_evaluation'], $row['reason'],
                                           $v['prediction']['trade_result'], $newWt, $v['prediction']['signal_evaluation'], $v['prediction']['reason']]);
                        } else {
                            $S['failed']++;
                            $stopNow = true;                                  // stop on DB error, position kept
                            break 3;
                        }
                    }
                }
            }
        }
        foreach ($files as $ff) release_day_file($ff);              // never leave downloaded temp files behind
        if (!empty($stopNow)) break;
        if ($state['pair'] >= count($pairs)) $S['days']++;
    }
    if ($state['pair'] >= count($pairs) || ($cfg['skip_weekends'] && $dow >= 6)) {
        $state['date'] = (new DateTime($state['date']))->modify('+1 day')->format('Y-m-d');
        $state['pair'] = 0;
    }
    if (time() - $t0 >= $budget) break;
}
if ($log) fclose($log);
file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));

$done = $state['date'] > $end;
echo "\n" . ($done ? 'DONE' : 'PAUSED at ' . $state['date'] . ' (run again to continue)') . "\n";
foreach (['days', 'stored', 'same', 'changed', 'repaired_outcome', 'written', 'failed', 'skipped_unmatched', 'skipped_target', 'skipped_pending'] as $k) printf("  %-18s %d\n", $k, $S[$k]);
if ($S['moves']) { arsort($S['moves']); echo "  changes:\n"; foreach ($S['moves'] as $m => $n) printf("    %-40s %d\n", $m, $n); }
if (!$commit) echo "\nDry run only. To write: add commit=1 (take a DB backup first). Old values go to regrade_log.csv.\n";
if (!$isCli && !$done && !$S['failed']) header('Refresh: 1');
if (!$isCli) ob_end_flush();

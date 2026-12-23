<?php
// =============================================================================
// UPGRADE V2 — RESUMABLE BACKFILL
//
// Walks day by day, pair by pair. For every (pair, day):
//   download GitHub file (or read local file for the current month)
//   -> scan alerts -> validate -> MD target -> evaluate win/loss
//   -> write DB -> DELETE the downloaded file.
// Memory stays tiny (one day-file at a time). Stops after time_budget seconds and
// saves its position, so a cron job / page refresh simply continues.
//
// SAFE BY DEFAULT: nothing is written to the DB unless commit=1.
//
// CLI  : php backfill.php start=2016-01-01 end=2016-12-31 pairs=AUDCAD,EURUSD [commit=1] [reset=1]
// Web  : backfill.php?start=2016-01-01&end=2016-12-31&commit=1   (auto-refreshes until done)
// =============================================================================

ini_set('display_errors', 1);
error_reporting(E_ALL);
ini_set('memory_limit', '128M');
set_time_limit(0);

$cfg = require __DIR__ . '/config.php';
require_once __DIR__ . '/source.php';
require_once __DIR__ . '/engine.php';

$isCli = php_sapi_name() === 'cli';
$args  = $isCli ? (function () { parse_str(implode('&', array_slice($GLOBALS['argv'], 1)), $a); return $a; })() : $_GET;

$commit = ($args['commit'] ?? '0') === '1';
$start  = $args['start'] ?? '2016-01-01';
$end    = $args['end']   ?? date('Y-m-d', strtotime('yesterday'));
$pairs  = isset($args['pairs']) ? array_values(array_intersect(explode(',', strtoupper($args['pairs'])), $cfg['pairs'])) : $cfg['pairs'];
$budget = (int)($args['budget'] ?? $cfg['time_budget']);

// Buffer the whole page: the 'Refresh' header at the very end can only be sent if nothing was flushed yet.
if (!$isCli) { ob_start(); header('Content-Type: text/plain; charset=utf-8'); }

// ---- state ------------------------------------------------------------------
$state = ['date' => $start, 'pair' => 0, 'stats' => []];
if (($args['reset'] ?? '0') !== '1' && is_file($cfg['state_file'])) {
    $saved = json_decode(file_get_contents($cfg['state_file']), true);
    if (is_array($saved) && ($saved['key'] ?? '') === md5("$start|$end|" . implode(',', $pairs) . "|" . (int)$commit)) {
        $state = $saved;
    }
}
$stateKey = md5("$start|$end|" . implode(',', $pairs) . "|" . (int)$commit);
$S =& $state['stats'];
foreach (['files','missing','alerts','valid','rejected','win','loss','setup_not_formed','pending','csv_dir_mismatch','db_dupes'] as $k) $S[$k] ??= 0;
$S['reject_reasons'] ??= [];

// ---- db ---------------------------------------------------------------------
$conn = null;
if ($commit || ($args['news'] ?? '0') === '1') {
    require dirname(__DIR__) . '/db.php';       // provides $conn
    mysqli_report(MYSQLI_REPORT_OFF);
    if ($commit && $conn->query("SHOW COLUMNS FROM prediction_trade_data LIKE 'reason'")->num_rows === 0) {
        die("Column missing. Run add_reason_column.sql first.\n");
    }
    if ($commit && $conn->query("SHOW COLUMNS FROM prediction_trade_data LIKE 'signal_generation_ist'")->num_rows === 0) {
        die("Columns not renamed yet. Run rename_time_columns.sql first.\n");
    }
    if ($commit && $conn->query("SHOW COLUMNS FROM trade_outcome_details LIKE 'win_type'")->num_rows === 0) {
        die("Column win_type missing. Run add_win_type_column.sql first.\n");
    }
}

function load_news($conn, string $date): array
{
    if (!$conn) return [];
    $ist = new DateTimeZone('Asia/Kolkata');
    $st  = $conn->prepare("SELECT impact, event_date, event_time FROM economic_events WHERE event_date = ?");
    if (!$st) die("Cannot read economic_events ({$conn->error}). Fix this first — running without news would change the results.\n");
    $st->bind_param('s', $date);
    $st->execute();
    $st->bind_result($impact, $evDate, $evTime);
    $out = [];
    while ($st->fetch()) {
        // same rule as the old evaluator: a TIME-only value (<= 8 chars) belongs to event_date; a full DATETIME is used as is.
        // (Without this, a TIME-only value would be dated TODAY and never match a historical candle.)
        $raw = trim((string)$evTime);
        $str = (strlen($raw) <= 8) ? $evDate . ' ' . $raw : $raw;
        try { $out[] = ['impact' => (int)$impact, 'time' => (new DateTime($str, $ist))->getTimestamp()]; }
        catch (Exception $e) {}
    }
    $st->close();
    return $out;
}

// Returns 'ok' | 'dupe' (already stored, skipped) | 'fail' (DB error, nothing stored).
// raw + prediction + outcome are written in ONE transaction: all or nothing, so a failed
// prediction insert can never leave an orphan raw row that makes a re-run skip the signal.
function write_signal(mysqli $conn, array $s, array $cfg, string $date): string
{
    $v   = db_values($cfg, $s, $date);               // same values db_preview.php shows
    $utc = $v['raw_signal_generation_ist'];          // IST (variable name kept short; value is IST)

    $chk = $conn->prepare("SELECT id FROM raw_trade_data WHERE pair_name = ? AND signal_generation_ist = ? LIMIT 1");
    $chk->bind_param('ss', $s['pair'], $utc);
    $chk->execute();
    $chk->store_result();
    $dupe = $chk->num_rows > 0;
    $chk->close();
    if ($dupe) return 'dupe';

    $conn->begin_transaction();
    $fail = function (string $what, mysqli_stmt $st) use ($conn): string {
        echo "  {$what} failed: {$st->error}  -> rolled back\n";
        $st->close();
        $conn->rollback();
        return 'fail';
    };

    $o = $s['ohlc'];
    $st = $conn->prepare(
        "INSERT INTO raw_trade_data (pair_name,O1,H1,L1,C1,O2,H2,L2,C2,O3,H3,L3,C3,O4,H4,L4,C4,O5,H5,L5,C5,signal_generation_ist)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
    );
    $st->bind_param('sdddddddddddddddddddds', $s['pair'],
        $o[0]['O'],$o[0]['H'],$o[0]['L'],$o[0]['C'], $o[1]['O'],$o[1]['H'],$o[1]['L'],$o[1]['C'],
        $o[2]['O'],$o[2]['H'],$o[2]['L'],$o[2]['C'], $o[3]['O'],$o[3]['H'],$o[3]['L'],$o[3]['C'],
        $o[4]['O'],$o[4]['H'],$o[4]['L'],$o[4]['C'], $utc);
    if (!$st->execute()) return $fail('raw insert', $st);
    $rawId = $conn->insert_id;
    $st->close();

    $p = $v['prediction'];
    $result = $p['trade_result'];
    // signal_evaluation is set explicitly to the historical IST result time (NOT left to a default = today)
    $st = $conn->prepare(
        "INSERT INTO prediction_trade_data (raw_trade_id, pair_name, price_target, trade_direction, sent_status, trade_result, reason, signal_generation_ist, signal_evaluation)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $st->bind_param('isdsissss', $rawId, $p['pair_name'], $p['price_target'], $p['trade_direction'], $p['sent_status'],
        $p['trade_result'], $p['reason'], $p['signal_generation_ist'], $p['signal_evaluation']);
    if (!$st->execute()) return $fail('prediction insert', $st);
    $st->close();

    if ($v['outcome'] !== null) {
        $o = $v['outcome'];
        // created_at (row-insert time) is also set to the historical result time, not "today"
        $st = $conn->prepare(
            "INSERT INTO trade_outcome_details (raw_trade_id, pair_name, trade_result, win_type, signal_evaluation, win_loss_price, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $st->bind_param('issssds', $rawId, $p['pair_name'], $o['trade_result'], $o['win_type'], $o['signal_evaluation'], $o['win_loss_price'], $o['signal_evaluation']);
        if (!$st->execute()) return $fail('outcome insert', $st);
        $st->close();
    }
    $conn->commit();
    return 'ok';
}

function save_state(array $cfg, array $state): void
{
    file_put_contents($cfg['state_file'], json_encode($state, JSON_PRETTY_PRINT));
}

// ---- main loop ----------------------------------------------------------------
$t0 = time();
$handledStart = $S['files'] + $S['missing'];          // pair-days handled before this run (for the speed / ETA line)
echo ($commit ? "COMMIT MODE" : "DRY RUN (no DB writes — add commit=1)") . "  {$start} -> {$end}  pairs=" . count($pairs) . "\n";
$ist   = new DateTimeZone('Asia/Kolkata');
$date  = $state['date'];
$pi    = $state['pair'];
$news  = null; $newsDate = null;
$done  = false;
$stopErr = false;                                   // set on a network/DB error: stop, keep position, retry next run

while (true) {
    if ($date > $end) { $done = true; break; }

    $dow = (int)(new DateTime($date, $ist))->format('N');
    if ($cfg['skip_weekends'] && $dow >= 6) { $date = date('Y-m-d', strtotime("$date +1 day")); $pi = 0; continue; }

    if ($newsDate !== $date) {
        $news = load_news($conn, $date); $newsDate = $date;
        if ($news && ($state['news_counted'] ?? '') !== $date) {                // count each day once, even when a day is resumed mid-way
            $S['days_with_news'] = ($S['days_with_news'] ?? 0) + 1;             // shows how much of the range actually has news data
            $state['news_counted'] = $date;
        }
    }
    $dayComplete = $date < date('Y-m-d');

    for (; $pi < count($pairs); $pi++) {
        if (time() - $t0 >= $budget) break 2;
        $pair = $pairs[$pi];

        $f = null;
        try {
            $f = acquire_day_file($cfg, $pair, $date);
            if (!$f) { $S['missing']++; continue; }
            $S['files']++;
            $candles = read_day_candles($f['path'], $date);
        } catch (RuntimeException $e) {
            // network / GitHub error: stop cleanly. The position is saved below and this exact
            // pair/day is retried on the next run (nothing is lost, nothing is skipped).
            echo "  ERROR {$pair} {$date}: " . $e->getMessage() . "\n";
            $stopErr = true;
            break 2;
        } finally {
            release_day_file($f);                       // delete the download immediately
        }
        if (count($candles) < 5) { $state['date'] = $date; $state['pair'] = $pi + 1; $state['key'] = $stateKey; save_state($cfg, $state); continue; }

        $r = scan_day($cfg, $pair, $date, $candles, $news, $dayComplete);
        unset($candles);

        $S['alerts'] += $r['alerts'];
        foreach ($r['rejected'] as $why => $cnt) {
            $S['reject_reasons'][$why] = ($S['reject_reasons'][$why] ?? 0) + $cnt;
            if (strpos($why, 'outside') === false) $S['rejected'] += $cnt;
        }
        foreach ($r['signals'] as $s) {
            $S['valid']++;
            $res = $s['eval']['result'];
            $S[$res] = ($S[$res] ?? 0) + 1;
            if (!$s['csv_alert_agrees']) $S['csv_dir_mismatch']++;
            $ts = (new DateTime('@' . $s['alert_time']))->setTimezone($ist)->format('H:i');
            echo sprintf("  %s %s %s %-4s tgt=%.5f %-16s -> %s\n", $date, $ts, $pair, $s['direction'], $s['target'], $s['case'], $s['reason']);
            if (!$commit) continue;
            // 'pending' = result not known yet (today / still running): never stored, because a
            // later run would see the row as a duplicate and could never complete it.
            if ($res === 'pending') { $S['skipped_pending'] = ($S['skipped_pending'] ?? 0) + 1; continue; }
            $w = write_signal($conn, $s, $cfg, $date);
            if ($w === 'dupe') $S['db_dupes']++;
            elseif ($w === 'fail') { $S['db_errors'] = ($S['db_errors'] ?? 0) + 1; $stopErr = true; break 3; }   // stop on DB error, position kept
        }
        // pair-day fully done -> remember the position (a crash/kill never repeats or skips work)
        $state['date'] = $date; $state['pair'] = $pi + 1; $state['key'] = $stateKey; save_state($cfg, $state);
    }

    $pi = 0;
    $date = date('Y-m-d', strtotime("$date +1 day"));
}

$state['date'] = $date; $state['pair'] = $pi; $state['key'] = $stateKey;
save_state($cfg, $state);

// ---- progress + speed + ETA (an estimate: ~5 of 7 calendar days are trading days) ----------------
try {
    $d0 = new DateTime($start); $d1 = new DateTime($end); $dc = new DateTime(min($date, $end));
    $spanDays = max(1, (int)$d0->diff($d1)->days + 1);
    $doneDays = max(0, min($spanDays, (int)$d0->diff($dc)->days));
    if ($done) $doneDays = $spanDays;
    $runSecs  = max(1, time() - $t0);
    $runPairDays = ($S['files'] + $S['missing']) - $handledStart;
    $rate     = $runPairDays / $runSecs;
    $remaining = max(0, ($spanDays - $doneDays) * (5 / 7) * count($pairs));
    $etaSecs  = $rate > 0 ? $remaining / $rate : null;
    $fmtEta   = $done ? 'finished' : ($etaSecs === null ? 'n/a' : ($etaSecs >= 3600 ? floor($etaSecs / 3600) . 'h ' . floor(fmod($etaSecs, 3600) / 60) . 'm' : ceil($etaSecs / 60) . 'm'));
    echo sprintf("\nPROGRESS %.1f%%  (reached %s of %s..%s) | this run: %d pair-days in %ds = %.1f/s | ETA ~ %s\n",
        100 * $doneDays / $spanDays, min($date, $end), $start, $end, $runPairDays, $runSecs, $rate, $fmtEta);
} catch (Exception $e) { /* progress line is optional */ }

echo "\n" . ($done ? "DONE" : ($stopErr ? "STOPPED on an error at {$date} / " . ($pairs[$pi] ?? '-') . " (fix the cause, then run again — it resumes here)"
                                         : "PAUSED at {$date} / " . ($pairs[$pi] ?? '-') . " (run again to continue)")) . "\n";
echo json_encode($S, JSON_PRETTY_PRINT) . "\n";
if (!$isCli && !$done && !$stopErr) {                       // auto-continue; no refresh after DONE or an error
    $q = $_GET; unset($q['reset']);                          // reset=1 must only apply to the FIRST request, never to the refreshes
    header('Refresh: 2; url=' . strtok($_SERVER['REQUEST_URI'], '?') . '?' . http_build_query($q));
}

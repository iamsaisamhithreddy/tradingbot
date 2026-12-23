<?php
/**
 * edge.php: win-rate statistics for the desktop app's "Edge stats" tool
 * URL : https://tradeedify.in/windows-app/edge.php?key=APP_KEY&days=90[&pair=EURUSD][&from=2026-01-01&to=2026-10-31]
 *
 * Uses the upgrade_v2 columns:
 *   prediction_trade_data.signal_generation_ist  (IST signal time)
 *   prediction_trade_data.signal_evaluation      (IST time the result was decided)
 *   prediction_trade_data.reason                 (why a setup did not form)
 *   trade_outcome_details.win_type               ('Direct' / 'MTG1')
 *
 * Read-only: only SELECTs. Everything is aggregated in MySQL so the reply stays small.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require __DIR__ . '/config.php';
tdfy_check_app_key();
date_default_timezone_set('Asia/Kolkata');
@set_time_limit(60);

function out(array $d): void { echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

/* ------------------------------ params ------------------------------ */
$isDate = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v);
$to   = $isDate($_GET['to'] ?? null) ? $_GET['to'] : date('Y-m-d');
if ($isDate($_GET['from'] ?? null)) {
    $from = $_GET['from'];
} else {
    $days = max(1, min(4000, (int)($_GET['days'] ?? 90)));
    $from = date('Y-m-d', strtotime("$to -" . ($days - 1) . ' days'));
}
if ($from > $to) [$from, $to] = [$to, $from];
$pair = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)($_GET['pair'] ?? '')));
if ($pair !== '' && !preg_match('/^[A-Z]{6}$/', $pair)) $pair = '';

$where  = "p.signal_generation_ist >= ? AND p.signal_generation_ist < DATE_ADD(?, INTERVAL 1 DAY)";
$params = ["$from 00:00:00", "$to 00:00:00"];
if ($pair !== '') { $where .= " AND REPLACE(REPLACE(UPPER(p.pair_name), '/', ''), ' ', '') = ?"; $params[] = $pair; }

// normalised result: win / loss / snf (setup not formed) / pending
$RES = "CASE LOWER(TRIM(p.trade_result))
          WHEN 'win' THEN 'win' WHEN 'loss' THEN 'loss'
          WHEN 'setup_not_formed' THEN 'snf' WHEN 'setup not formed' THEN 'snf'
          ELSE 'pending' END";
$WT  = "CASE WHEN LOWER(TRIM(p.trade_result)) = 'win' THEN
          CASE WHEN UPPER(t.win_type) = 'MTG1' THEN 'mtg1' WHEN UPPER(t.win_type) = 'DIRECT' THEN 'direct' ELSE 'unknown' END
        ELSE NULL END";
$PAIR = "REPLACE(REPLACE(UPPER(p.pair_name), '/', ''), ' ', '')";
$FROM = "FROM prediction_trade_data p LEFT JOIN trade_outcome_details t ON t.raw_trade_id = p.raw_trade_id WHERE $where";

try {
    $db = tdfy_db();
    $q = function (string $sql) use ($db, $params) { $st = $db->prepare($sql); $st->execute($params); return $st->fetchAll(PDO::FETCH_ASSOC); };

    /** grouped counts: one row per group key with signals / win / loss / snf / direct / mtg1 */
    $grouped = function (string $keyExpr) use ($q, $RES, $WT, $FROM) {
        $rows = $q("SELECT $keyExpr AS k, $RES AS r, $WT AS w, COUNT(*) AS n $FROM GROUP BY k, r, w");
        $g = [];
        foreach ($rows as $row) {
            $k = (string)$row['k'];
            $g[$k] ??= ['key' => $k, 'signals' => 0, 'win' => 0, 'loss' => 0, 'snf' => 0, 'pending' => 0, 'direct' => 0, 'mtg1' => 0];
            $n = (int)$row['n'];
            $g[$k]['signals'] += $n;
            $g[$k][$row['r']] += $n;
            if ($row['w'] === 'direct') $g[$k]['direct'] += $n;
            if ($row['w'] === 'mtg1')   $g[$k]['mtg1']   += $n;
        }
        return array_values($g);
    };

    $total   = $grouped("'all'");
    $byPair  = $grouped($PAIR);
    $byHour  = $grouped("HOUR(p.signal_generation_ist)");
    $byDow   = $grouped("DAYOFWEEK(p.signal_generation_ist)");          // 1 = Sunday … 7 = Saturday
    $byDir   = $grouped("p.trade_direction");
    $byMonth = $grouped("DATE_FORMAT(p.signal_generation_ist, '%Y-%m')");
    $byDay   = $grouped("DATE(p.signal_generation_ist)");

    // pair × hour matrix (wins / losses only)
    $matrix = [];
    foreach ($q("SELECT $PAIR AS pr, HOUR(p.signal_generation_ist) AS h, $RES AS r, COUNT(*) AS n $FROM
                 AND LOWER(TRIM(p.trade_result)) IN ('win','loss') GROUP BY pr, h, r") as $row) {
        $k = $row['pr'] . '|' . $row['h'];
        $matrix[$k] ??= ['pair' => $row['pr'], 'hour' => (int)$row['h'], 'win' => 0, 'loss' => 0];
        $matrix[$k][$row['r']] += (int)$row['n'];
    }

    // why setups did not form (new `reason` column)
    $reasons = $q("SELECT COALESCE(NULLIF(TRIM(p.reason), ''), '(no reason stored)') AS rsn, COUNT(*) AS n $FROM
                   AND $RES = 'snf' GROUP BY rsn ORDER BY n DESC LIMIT 12");

    // speed: minutes from signal to result, wins vs losses (signal_evaluation − signal_generation_ist)
    $speed = $q("SELECT $RES AS r, COUNT(*) AS n,
                        AVG(TIMESTAMPDIFF(MINUTE, p.signal_generation_ist, p.signal_evaluation)) AS avg_min,
                        MAX(TIMESTAMPDIFF(MINUTE, p.signal_generation_ist, p.signal_evaluation)) AS max_min
                 $FROM AND p.signal_evaluation IS NOT NULL AND p.signal_evaluation >= p.signal_generation_ist
                 GROUP BY r");

    // the latest 60 resolved trades (for streaks and the results strip)
    $recent = $q("SELECT $PAIR AS pair, p.trade_direction AS dir, $RES AS r, $WT AS w,
                         p.signal_generation_ist AS sig, p.signal_evaluation AS ev
                  $FROM AND LOWER(TRIM(p.trade_result)) IN ('win','loss')
                  ORDER BY p.signal_generation_ist DESC LIMIT 60");
} catch (Throwable $e) {
    $msg = $e->getMessage();
    if (stripos($msg, 'Unknown column') !== false) {
        $msg .= ' — run upgrade_v2/rename_time_columns.sql, add_reason_column.sql and add_win_type_column.sql first.';
    }
    out(['ok' => false, 'error' => 'Database: ' . $msg]);
}

out([
    'ok'       => true,
    'from'     => $from,
    'to'       => $to,
    'pair'     => $pair ?: null,
    'payout'   => 0.85,
    'total'    => $total[0] ?? ['key' => 'all', 'signals' => 0, 'win' => 0, 'loss' => 0, 'snf' => 0, 'pending' => 0, 'direct' => 0, 'mtg1' => 0],
    'by_pair'  => $byPair,
    'by_hour'  => $byHour,
    'by_dow'   => $byDow,
    'by_dir'   => $byDir,
    'by_month' => $byMonth,
    'by_day'   => $byDay,
    'matrix'   => array_values($matrix),
    'reasons'  => array_map(fn($r) => ['reason' => $r['rsn'], 'n' => (int)$r['n']], $reasons),
    'speed'    => array_map(fn($r) => ['r' => $r['r'], 'n' => (int)$r['n'], 'avg_min' => $r['avg_min'] !== null ? round((float)$r['avg_min'], 1) : null, 'max_min' => $r['max_min'] !== null ? (int)$r['max_min'] : null], $speed),
    'recent'   => array_map(fn($r) => ['pair' => $r['pair'], 'dir' => $r['dir'], 'r' => $r['r'], 'w' => $r['w'], 'sig' => $r['sig'], 'ev' => $r['ev']], $recent),
]);

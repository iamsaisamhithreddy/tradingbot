<?php
// =============================================================================
// UPGRADE V2 - EXPIRY & SPOT LAB          (READ-ONLY: writes nothing to the database)
//
// Same signals, same entry (open of the trade candle = close of the last streak candle), but:
//   1. LONGER BINARY EXPIRY: is price on the winning side after 1..12 candles (5..60 minutes)?
//      expiry 1 candle = exactly today's "Direct" result (self-check on the page).
//   2. SPOT / CFD STYLE: take-profit and stop-loss in multiples of the setup range (average C1-C3 range),
//      closed after 12 candles if neither is hit; a candle that touches both counts as the STOP (pessimistic).
//      Shown in pips after your spread, so the payout handicap of binaries is gone.
//
//   upgrade_v2/expiry_lab.php?view=scan&budget=30&reset=1     1. scan (reads the GitHub candles, ~3-5 min, continues by itself)
//   upgrade_v2/expiry_lab.php                                2. results
// =============================================================================
ini_set('display_errors', 1);
error_reporting(E_ALL);
ini_set('memory_limit', '512M');

$cfg = require __DIR__ . '/config.php';
require_once __DIR__ . '/source.php';
require_once __DIR__ . '/engine.php';

$isCli = php_sapi_name() === 'cli';
$args  = $isCli ? (function () { parse_str(implode('&', array_slice($GLOBALS['argv'], 1)), $a); return $a; })() : $_GET;
$view  = ($args['view'] ?? '') === 'scan' ? 'scan' : 'sum';
$h     = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };

const EX_K = 12;                                   // candles after entry (60 minutes)
$GRID = [0.5, 1.0, 1.5, 2.0];                      // TP / SL sizes in setup ranges
$csvFile   = __DIR__ . '/expiry_events.csv';
$stateFile = __DIR__ . '/expiry_scan_state.json';
$cols = ['pair', 'sig', 'cls', 'dir', 'avg'];
for ($k = 1; $k <= EX_K; $k++) $cols[] = "e$k";
foreach ($GRID as $tp) foreach ($GRID as $sl) $cols[] = "r_{$tp}_{$sl}";

// outcome numbers for one signal (null when the candles needed are not in the file)
function ex_features(array $c, array $idx, array $s, array $grid): ?array
{
    $ev = $s['eval'];
    if (!isset($ev['time'], $idx[$ev['time']])) return null;
    $evIdx = $idx[$ev['time']];
    $t = ($ev['result'] === 'win' && $ev['reason'] === 'Direct Win') ? $evIdx : $evIdx - 1;   // trade candle
    if ($t < 1) return null;
    $o = $s['ohlc'];
    $avg = (($o[0]['H'] - $o[0]['L']) + ($o[1]['H'] - $o[1]['L']) + ($o[2]['H'] - $o[2]['L'])) / 3;
    if ($avg <= 0) return null;
    $d = $s['direction'] === 'UP' ? 1 : -1;                       // bet direction
    $entry = $c[$t]['open']; $n = count($c);
    $out = ['avg' => $avg];
    for ($k = 1; $k <= EX_K; $k++) {
        $j = $t + $k - 1;
        if ($j >= $n) { $out["e$k"] = -1; continue; }
        $x = ($c[$j]['close'] - $entry) * $d;
        $out["e$k"] = $x > 0 ? 1 : ($x < 0 ? 0 : 2);               // 2 = tie (counts as a loss)
    }
    $last = min($n - 1, $t + EX_K - 1);
    foreach ($grid as $tp) foreach ($grid as $sl) {
        $r = null;
        for ($j = $t; $j <= $last; $j++) {
            $fav = $d > 0 ? $c[$j]['high'] - $entry : $entry - $c[$j]['low'];
            $adv = $d > 0 ? $entry - $c[$j]['low'] : $c[$j]['high'] - $entry;
            if ($adv >= $sl * $avg) { $r = -$sl; break; }             // stop first when both are touched
            if ($fav >= $tp * $avg) { $r = $tp; break; }
        }
        if ($r === null) $r = ($c[$last]['close'] - $entry) * $d / $avg;   // time exit after 12 candles
        $out["r_{$tp}_{$sl}"] = round($r, 4);
    }
    return $out;
}

function ex_fetch_many(array $cfg, array $batch): array
{
    $out = array_fill(0, count($batch), false);
    if (!is_dir($cfg['temp_dir'])) @mkdir($cfg['temp_dir'], 0755, true);
    $mh = curl_multi_init(); $hs = [];
    foreach ($batch as $k => [$pair, $date]) {
        if (is_local_day($date)) { $out[$k] = acquire_day_file($cfg, $pair, $date); continue; }
        $name = "FX_{$pair}-{$date}.csv"; $year = substr($date, 0, 4);
        $url = "https://raw.githubusercontent.com/{$cfg['github_owner']}/{$cfg['repo_prefix']}{$year}/{$cfg['branch']}/{$pair}/{$name}";
        $tmp = $cfg['temp_dir'] . '/ex_' . $name . '.' . getmypid() . '.' . $k; $fh = fopen($tmp, 'wb'); if (!$fh) continue;
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40]);
        curl_multi_add_handle($mh, $ch); $hs[$k] = [$ch, $fh, $tmp];
    }
    $running = 0;
    do { curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1.0); } while ($running > 0);
    foreach ($hs as $k => [$ch, $fh, $tmp]) {
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($mh, $ch); if (PHP_VERSION_ID < 80000) curl_close($ch); fclose($fh);
        if ($code === 200) $out[$k] = ['path' => $tmp, 'temp' => true];
        elseif ($code === 404) { @unlink($tmp); }       // stays false -> acquire_day_file tries the tradingbot repo too
        else @unlink($tmp);
    }
    curl_multi_close($mh);
    return $out;
}

// =============================================================================
// 1. SCAN
// =============================================================================
if ($view === 'scan'):
    set_time_limit(0);
    if (!$isCli) { ob_start(); header('Content-Type: text/plain; charset=utf-8'); }
    require dirname(__DIR__) . '/db.php';                  // provides $conn (read only)
    mysqli_report(MYSQLI_REPORT_OFF);
    $budget = max(5, (int)($args['budget'] ?? 30));
    $par    = max(1, min(24, (int)($args['par'] ?? 10)));
    $reset  = ($args['reset'] ?? '0') === '1';
    $IST    = new DateTimeZone('Asia/Kolkata');

    $list = [];
    $q = "SELECT p.pair_name, DATE(p.signal_generation_ist) AS d FROM prediction_trade_data p
          WHERE p.trade_result IN ('win','loss') GROUP BY p.pair_name, DATE(p.signal_generation_ist) ORDER BY d, p.pair_name";
    if ($res = $conn->query($q)) { while ($x = $res->fetch_row()) $list[] = [$x[0], $x[1]]; $res->free(); }
    else die("Cannot read prediction_trade_data: {$conn->error}\n");
    $total = count($list);
    if ($total === 0) die("No stored win/loss trades.\n");
    $key = md5(implode(',', $cols) . '|' . $total . '|' . $list[0][1] . '|' . $list[$total - 1][1]);

    $state = ['key' => $key, 'i' => 0, 'rows' => 0, 'files' => 0, 'missing' => 0, 'noidx' => 0];
    if (!$reset && is_file($stateFile)) { $s = json_decode((string)file_get_contents($stateFile), true); if (is_array($s) && ($s['key'] ?? '') === $key && is_file($csvFile)) $state = $s; }
    if ($state['i'] === 0) file_put_contents($csvFile, implode(',', $cols) . "\n");

    $newsFor = function (string $date) use ($conn, $IST) {
        $st = $conn->prepare("SELECT impact, event_date, event_time FROM economic_events WHERE event_date = ?");
        if (!$st) return [];
        $st->bind_param('s', $date); $st->execute(); $st->bind_result($impact, $evDate, $evTime); $out = [];
        while ($st->fetch()) {
            $raw = trim((string)$evTime); $str = (strlen($raw) <= 8) ? $evDate . ' ' . $raw : $raw;
            try { $out[] = ['impact' => (int)$impact, 'time' => (new DateTime($str, $IST))->getTimestamp()]; } catch (Exception $e) { }
        }
        $st->close(); return $out;
    };

    echo "EXPIRY SCAN: {$total} pair-days with stored trades\n";
    $t0 = time(); $out = fopen($csvFile, 'a'); $stopErr = false; $newsDate = null; $news = [];
    for ($i = $state['i']; $i < $total; ) {
        if (time() - $t0 >= $budget) break;
        $batch = array_slice($list, $i, $par); $bn = count($batch);
        $files = ex_fetch_many($cfg, $batch);
        for ($bi = 0; $bi < $bn; $bi++, $i++) {
            [$pair, $date] = $batch[$bi]; $f = $files[$bi];
            if ($f === false) {
                try { $f = acquire_day_file($cfg, $pair, $date); }
                catch (RuntimeException $e) { echo "  ERROR {$pair} {$date}: " . $e->getMessage() . "\n"; $stopErr = true;
                    for ($k = $bi + 1; $k < $bn; $k++) release_day_file($files[$k] ?: null); break 2; }
            }
            $state['i'] = $i + 1;
            if ($f === null) { $state['missing']++; continue; }
            $state['files']++;
            $candles = read_day_candles($f['path'], $date); release_day_file($f);
            if (count($candles) < 5) continue;
            if ($newsDate !== $date) { $news = $newsFor($date); $newsDate = $date; }
            $idx = []; foreach ($candles as $k => $c) $idx[$c['time']] = $k;
            $r = scan_day($cfg, $pair, $date, $candles, $news, true);
            foreach ($r['signals'] as $sg) {
                $rs = $sg['eval']['result']; if ($rs !== 'win' && $rs !== 'loss') continue;
                $feat = ex_features($candles, $idx, $sg, $GRID);
                if ($feat === null) { $state['noidx']++; continue; }
                $cls = $rs === 'loss' ? 'L' : ($sg['eval']['reason'] === 'Direct Win' ? 'D' : 'M');
                $row = [$pair, (new DateTime('@' . $sg['alert_time']))->setTimezone($IST)->format('Y-m-d H:i:s'), $cls, $sg['direction']];
                foreach (array_slice($cols, 4) as $cn) $row[] = $feat[$cn];
                fputcsv($out, $row); $state['rows']++;
            }
        }
        file_put_contents($stateFile, json_encode($state));
    }
    fclose($out); file_put_contents($stateFile, json_encode($state));
    $done = $state['i'] >= $total;
    printf("PROGRESS %.1f%% (%d of %d) | trades written %d | files %d, missing %d, unreadable %d\n",
        100 * $state['i'] / $total, $state['i'], $total, $state['rows'], $state['files'], $state['missing'], $state['noidx']);
    echo $done ? "DONE - open expiry_lab.php for the results.\n" : ($stopErr ? "STOPPED on an error (reload to retry)\n" : "PAUSED (continues automatically)\n");
    if (!$isCli && !$done && !$stopErr) { $q2 = $_GET; unset($q2['reset']); header('Refresh: 2; url=' . strtok($_SERVER['REQUEST_URI'], '?') . '?' . http_build_query($q2)); }
    exit;
endif;

// =============================================================================
// 2. RESULTS
// =============================================================================
$payout = max(0.1, min(2.0, (float)($args['payout'] ?? 0.8)));
$be     = 1 / (1 + $payout);
$spread = max(0.0, min(20.0, (float)($args['spread'] ?? 1.0)));       // pips, round trip
$split  = '2021-07-01';
$fmt    = fn($v) => $v === null ? '-' : number_format(100 * $v, 1) . '%';
$wilson = function (int $w, int $n) { if ($n <= 0) return [0, 0]; $z = 1.96; $p = $w / $n; $d = 1 + $z * $z / $n; $c = $p + $z * $z / (2 * $n);
    $m = $z * sqrt(($p * (1 - $p) + $z * $z / (4 * $n)) / $n); return [max(0, ($c - $m) / $d), min(1, ($c + $m) / $d)]; };

echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Expiry and Spot Test</title><style>
 body{font-family:Arial,Helvetica,sans-serif;margin:16px;max-width:1000px;color:#222;font-size:15px}
 table{border-collapse:collapse;font-size:14px;margin:6px 0} th,td{border:1px solid #ddd;padding:4px 9px;text-align:right} th{background:#f3f3f3} td.l,th.l{text-align:left}
 .g{background:#e3f6e3} .r{background:#fbe5e5} .muted{color:#666;font-size:13px} form{background:#f4f6f8;border:1px solid #dde;padding:10px;border-radius:8px}
 .verdict{border-radius:10px;padding:14px;margin:14px 0;font-size:17px} .no{background:#fdecea;border:2px solid #e57373} .yes{background:#e8f5e9;border:2px solid #66bb6a}
</style></head><body><h2>Does the reversal work with a longer expiry, or as a spot trade?</h2><p class="muted">Read-only. Same signals and entry as the strategy (open of the trade candle).</p>';
if (!is_file($csvFile)) { echo '<p>No data yet. Run <a href="?view=scan&amp;budget=30&amp;reset=1">expiry_lab.php?view=scan&amp;budget=30&amp;reset=1</a> first (a few minutes, continues by itself).</p></body></html>'; exit; }

echo '<form method="get">Binary payout <input name="payout" value="' . $h($payout) . '" size="4"> &nbsp; Spot spread (pips, round trip) <input name="spread" value="' . $h($spread) . '" size="4"> <button>Update</button></form>';

$fh = fopen($csvFile, 'r'); $hdr = fgetcsv($fh, 0, ',', '"', ''); $ix = array_flip($hdr); $nc = count($hdr);
$E = []; $S = []; $n = 0; $agree = 0;
for ($k = 1; $k <= EX_K; $k++) $E[$k] = ['n' => 0, 'w' => 0, 'n1' => 0, 'w1' => 0, 'n2' => 0, 'w2' => 0];
while (($d = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    if (count($d) !== $nc) continue;
    $n++; $old = $d[1] < $split;
    $isD = $d[$ix['cls']] === 'D'; if (((int)$d[$ix['e1']] === 1) === $isD) $agree++;
    for ($k = 1; $k <= EX_K; $k++) {
        $v = (int)$d[$ix["e$k"]]; if ($v < 0) continue; $w = $v === 1 ? 1 : 0;
        $E[$k]['n']++; $E[$k]['w'] += $w;
        if ($old) { $E[$k]['n1']++; $E[$k]['w1'] += $w; } else { $E[$k]['n2']++; $E[$k]['w2'] += $w; }
    }
    $avg = (float)$d[$ix['avg']]; $pip = substr($d[0], 3, 3) === 'JPY' ? 0.01 : 0.0001;
    foreach ($GRID as $tp) foreach ($GRID as $sl) {
        $key = "r_{$tp}_{$sl}"; $r = (float)$d[$ix[$key]];
        $pips = $r * $avg / $pip - $spread;
        $S[$key] = $S[$key] ?? ['n' => 0, 'sum' => 0.0, 'win' => 0, 'n1' => 0, 's1' => 0.0, 'n2' => 0, 's2' => 0.0, 'sq' => 0.0];
        $S[$key]['n']++; $S[$key]['sum'] += $pips; $S[$key]['sq'] += $pips * $pips; if ($pips > 0) $S[$key]['win']++;
        if ($old) { $S[$key]['n1']++; $S[$key]['s1'] += $pips; } else { $S[$key]['n2']++; $S[$key]['s2'] += $pips; }
    }
}
fclose($fh);

echo '<p class="muted">' . number_format($n) . ' trades. Self-check: expiry 1 candle agrees with the stored Direct result in <b>' . $fmt($n ? $agree / $n : null) . '</b> of trades (should be ~100%). Old / new split at ' . $split . '. Binary break-even at payout ' . $h($payout) . ' = <b>' . $fmt($be) . '</b>.</p>';

// ---- binary expiry table
$best = null;
echo '<h3>1. Binary with a longer expiry (no MTG)</h3><table><tr><th class="l">expiry</th><th>trades</th><th>win rate</th><th>95% range</th><th>old years</th><th>new years</th><th>profit per 1 staked</th></tr>';
for ($k = 1; $k <= EX_K; $k++) {
    $a = $E[$k]; if (!$a['n']) continue;
    $p = $a['w'] / $a['n']; [$lo, $hi] = $wilson($a['w'], $a['n']);
    $p1 = $a['n1'] ? $a['w1'] / $a['n1'] : null; $p2 = $a['n2'] ? $a['w2'] / $a['n2'] : null;
    $ok = $lo > $be && $p1 !== null && $p2 !== null && $p1 > $be && $p2 > $be; if ($ok) $best = $best ?? $k;
    echo '<tr class="' . ($ok ? 'g' : '') . '"><td class="l">' . ($k * 5) . ' min (' . $k . ' candle' . ($k > 1 ? 's' : '') . ')' . ($k === 1 ? ' = today\'s Direct' : '') . '</td><td>' . $a['n'] . '</td><td><b>' . $fmt($p) . '</b></td><td>' . $fmt($lo) . '-' . $fmt($hi) . '</td><td>' . $fmt($p1) . '</td><td>' . $fmt($p2) . '</td>'
       . '<td class="' . ($p * $payout - (1 - $p) > 0 ? 'g' : 'r') . '">' . sprintf('%+.3f', $p * $payout - (1 - $p)) . '</td></tr>';
}
echo '</table>';

// ---- spot table
$bestS = null; $bestKey = null;
echo '<h3>2. Spot / CFD trade: take-profit and stop-loss (sizes in setup ranges), time exit after 60 min</h3>'
   . '<p class="muted">Average result per trade in pips after a ' . $h($spread) . '-pip spread. A candle that touches both levels counts as a stop (pessimistic). Green = positive in old AND new years with t &gt; 2.</p>'
   . '<table><tr><th class="l">take-profit</th><th class="l">stop-loss</th><th>trades</th><th>winners</th><th>avg pips / trade</th><th>t</th><th>old years</th><th>new years</th></tr>';
foreach ($GRID as $tp) foreach ($GRID as $sl) {
    $a = $S["r_{$tp}_{$sl}"] ?? null; if (!$a || !$a['n']) continue;
    $m = $a['sum'] / $a['n']; $var = max(1e-12, $a['sq'] / $a['n'] - $m * $m); $t = $m / sqrt($var / $a['n']);
    $m1 = $a['n1'] ? $a['s1'] / $a['n1'] : null; $m2 = $a['n2'] ? $a['s2'] / $a['n2'] : null;
    $ok = $t > 2 && $m1 !== null && $m2 !== null && $m1 > 0 && $m2 > 0;
    if ($bestS === null || $m > $bestS) { $bestS = $m; $bestKey = "TP {$tp} / SL {$sl}"; }
    echo '<tr class="' . ($ok ? 'g' : ($m < 0 ? 'r' : '')) . '"><td class="l">' . $tp . ' &times; range</td><td class="l">' . $sl . ' &times; range</td><td>' . $a['n'] . '</td><td>' . $fmt($a['win'] / $a['n']) . '</td>'
       . '<td><b>' . sprintf('%+.2f', $m) . '</b></td><td>' . sprintf('%.1f', $t) . '</td><td>' . ($m1 === null ? '-' : sprintf('%+.2f', $m1)) . '</td><td>' . ($m2 === null ? '-' : sprintf('%+.2f', $m2)) . '</td></tr>';
}
echo '</table>';

$cls = ($best !== null) ? 'yes' : 'no';
echo '<div class="verdict ' . $cls . '">' . ($best !== null
    ? '<b>A longer binary expiry beats break-even</b> from ' . ($best * 5) . ' minutes, in old and new years. Paper-trade it before real money.'
    : '<b>No binary expiry from 5 to 60 minutes beats the break-even of ' . $fmt($be) . ' in both old and new years.</b>')
    . '<br><span style="font-size:15px">Best spot setting: ' . $h((string)$bestKey) . ' = ' . sprintf('%+.2f', (float)$bestS) . ' pips per trade on average (check its t and old/new columns above; with 16 settings tried, one may look good by luck).</span></div>';
echo '<p class="muted">Setup range = average high-low of C1-C3 (about the size of one normal candle in that setup). Pip = 0.0001, or 0.01 for JPY pairs. Spot results ignore swap and slippage.</p></body></html>';

<?php
// =============================================================================
// UPGRADE V2 - DAILY RANGE LEVELS LAB          (READ-ONLY: writes nothing to the database)
//
// Tests the "RANGE CALCULATOR" sheet (TRADING SHEET.xlsx):
//     R      = previous day high - low
//     POINTS = ABS(((R/287) - ROUNDDOWN(R,3)) / 2)        Forex except JPY
//     POINTS = ABS(((R/287) - ROUNDDOWN(R,1)) / 4)        JPY pairs
//     levels = day open +/- 1..4 x POINTS                 (TARGET-1 .. TARGET-4, up and down)
// Question: does price REVERSE at these levels (support / resistance) more often than at
// ordinary levels? Every first touch of a level is checked, and the same test is run on
//     control levels  = open +/- 0.5, 1.5, 2.5, 3.5 x POINTS   (half-way between your levels)
//     random levels   = open +/- random 0.5..4.5 x POINTS      (fixed random per pair-day)
// If your levels are real support/resistance they must beat the control and random levels.
//
//   upgrade_v2/levels_lab.php?view=scan&budget=30&reset=1          1. build the touch file (resumable, auto-continues)
//          optional: &from=2016-01-01&to=2026-05-31&open_at=05:30&par=10
//   upgrade_v2/levels_lab.php                                     2. results
//   upgrade_v2/levels_lab.php?view=chart&pair=EURUSD&date=2024-03-05   one day with the levels drawn
//
// Day: open = open of the first candle at/after open_at (IST) on that IST day file.
//      previous range = high-low of the 24 hours before that candle (previous file + current file).
// Outcomes per touch (bet direction = reversal: upper level -> DOWN, lower level -> UP):
//      a0/a1/a2 = entry AT the level price, expiry at close of the touch candle / +1 / +2 candles
//      n1/n2/n3 = colour of the 1st / 2nd / 3rd candle after the touch candle (entry on candle close)
// =============================================================================
ini_set('display_errors', 1);
error_reporting(E_ALL);
ini_set('memory_limit', '768M');

$cfg = require __DIR__ . '/config.php';
require_once __DIR__ . '/source.php';

$isCli = php_sapi_name() === 'cli';
$args  = $isCli ? (function () { parse_str(implode('&', array_slice($GLOBALS['argv'], 1)), $a); return $a; })() : $_GET;
$view  = in_array($args['view'] ?? '', ['scan', 'chart'], true) ? $args['view'] : 'sum';
$h     = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$IST   = new DateTimeZone('Asia/Kolkata');

$evFile    = __DIR__ . '/levels_events.csv';
$stateFile = __DIR__ . '/levels_scan_state.json';
$evCols    = ['pair', 'date', 'kind', 'side', 'mult', 'points', 'touch', 'thru', 'a0', 'a1', 'a2', 'n1', 'n2', 'n3'];

// ----------------------------------------------------------------------------- the sheet formula
function lv_points(string $pair, float $R): ?float
{
    if (substr($pair, 3, 3) === 'JPY') { $fl = floor($R * 10 + 1e-9) / 10;   $p = abs(($R / 287 - $fl) / 4); }
    else                               { $fl = floor($R * 1000 + 1e-9) / 1000; $p = abs(($R / 287 - $fl) / 2); }
    return $fl > 0 ? $p : null;          // range below 10 pips -> ROUNDDOWN = 0 -> levels collapse onto the open: day skipped
}
function lv_min(array $c): int { return (int)substr($c['ist'], 11, 2) * 60 + (int)substr($c['ist'], 14, 2); }

// levels of one day: [kind, side, mult]
function lv_levels(string $pair, string $date): array
{
    $out = [];
    foreach ([1, -1] as $side) {
        for ($k = 1; $k <= 4; $k++) $out[] = ['real', $side, (float)$k];
        foreach ([0.5, 1.5, 2.5, 3.5] as $m) $out[] = ['half', $side, $m];
    }
    mt_srand(crc32($pair . $date));
    foreach ([1, -1] as $side) for ($k = 0; $k < 4; $k++) $out[] = ['rand', $side, round(0.5 + 4.0 * mt_rand() / mt_getrandmax(), 3)];
    return $out;
}

// open index, open price and points for a day; null when not computable
function lv_day_setup(string $pair, array $prev, array $cur, int $openAt): ?array
{
    $o = null; foreach ($cur as $i => $c) if (lv_min($c) >= $openAt) { $o = $i; break; }
    if ($o === null) return null;
    $hi = -INF; $lo = INF;
    foreach ($prev as $c) if (lv_min($c) >= $openAt) { $hi = max($hi, $c['high']); $lo = min($lo, $c['low']); }
    for ($i = 0; $i < $o; $i++) { $hi = max($hi, $cur[$i]['high']); $lo = min($lo, $cur[$i]['low']); }
    if (!is_finite($hi) || $hi <= $lo) return null;
    $P = lv_points($pair, $hi - $lo);
    return $P === null ? null : ['o' => $o, 'open' => $cur[$o]['open'], 'R' => $hi - $lo, 'P' => $P];
}

// first touch of every level + outcomes
function lv_day_events(string $pair, string $date, array $cur, array $st): array
{
    $rows = []; $n = count($cur); $o = $st['o'];
    $res = function (float $x) { return $x > 0 ? 1 : ($x < 0 ? 0 : 2); };          // 1 = reversal bet won, 0 = lost, 2 = tie
    foreach (lv_levels($pair, $date) as [$kind, $side, $mult]) {
        $L = $st['open'] + $side * $mult * $st['P'];
        $t = null;
        for ($i = $o; $i < $n; $i++) if ($side > 0 ? $cur[$i]['high'] >= $L : $cur[$i]['low'] <= $L) { $t = $i; break; }
        $row = [$pair, $date, $kind, $side, $mult, round($st['P'], 6), '', -1, -1, -1, -1, -1, -1, -1];
        if ($t !== null) {
            $d = -$side;                                                          // reversal direction
            $entry = $side > 0 ? max($L, $cur[$t]['open']) : min($L, $cur[$t]['open']);   // gap through the level -> entry at the open
            $row[6] = substr($cur[$t]['ist'], 11, 5);
            $row[7] = ($cur[$t]['close'] - $L) * $side > 0 ? 1 : 0;              // touch candle closed through the level
            for ($e = 0; $e <= 2; $e++) { $j = $t + $e; $row[8 + $e] = $j < $n ? $res(($cur[$j]['close'] - $entry) * $d) : -1; }
            for ($e = 1; $e <= 3; $e++) { $j = $t + $e; $row[10 + $e] = $j < $n ? $res(($cur[$j]['close'] - $cur[$j]['open']) * $d) : -1; }
        }
        $rows[] = $row;
    }
    return $rows;
}

function lv_fetch_many(array $cfg, array $batch): array
{
    $out = array_fill(0, count($batch), false);
    if (!is_dir($cfg['temp_dir'])) @mkdir($cfg['temp_dir'], 0755, true);
    $mh = curl_multi_init(); $hs = [];
    foreach ($batch as $k => [$pair, $date]) {
        if (is_local_day($date)) { $out[$k] = acquire_day_file($cfg, $pair, $date); continue; }
        $name = "FX_{$pair}-{$date}.csv"; $year = substr($date, 0, 4);
        $url = "https://raw.githubusercontent.com/{$cfg['github_owner']}/{$cfg['repo_prefix']}{$year}/{$cfg['branch']}/{$pair}/{$name}";
        $tmp = $cfg['temp_dir'] . '/lv_' . $name . '.' . getmypid() . '.' . $k; $fh = fopen($tmp, 'wb'); if (!$fh) continue;
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40]);
        curl_multi_add_handle($mh, $ch); $hs[$k] = [$ch, $fh, $tmp];
    }
    $running = 0;
    do { curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1.0); } while ($running > 0);
    foreach ($hs as $k => [$ch, $fh, $tmp]) {
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($mh, $ch); if (PHP_VERSION_ID < 80000) curl_close($ch); fclose($fh);   // PHP 8 frees the handle itself
        if ($code === 200) $out[$k] = ['path' => $tmp, 'temp' => true];
        elseif ($code === 404) { @unlink($tmp); }       // stays false -> acquire_day_file tries the tradingbot repo too
        else @unlink($tmp);
    }
    curl_multi_close($mh);
    return $out;
}
function lv_open_at(array $args): int
{
    $s = (string)($args['open_at'] ?? '05:30');
    return preg_match('/^(\d{1,2}):(\d{2})$/', $s, $m) ? min(1439, (int)$m[1] * 60 + (int)$m[2]) : 330;
}

// =============================================================================
// 1. SCAN
// =============================================================================
if ($view === 'scan'):
    set_time_limit(0);
    if (!$isCli) { ob_start(); header('Content-Type: text/plain; charset=utf-8'); }   // buffer so the auto-continue header can still be sent at the end
    $isDate = function ($v) { return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : ''; };
    $from = $isDate($args['from'] ?? '') ?: '2016-01-01';
    $to   = $isDate($args['to'] ?? '') ?: (new DateTime('yesterday', $IST))->format('Y-m-d');
    $openAt = lv_open_at($args);
    $budget = max(5, (int)($args['budget'] ?? 30));
    $par    = max(1, min(24, (int)($args['par'] ?? 10)));
    $reset  = ($args['reset'] ?? '0') === '1';

    $dates = [];
    for ($d = new DateTime($from, $IST), $end = new DateTime($to, $IST); $d <= $end; $d->modify('+1 day'))
        if ((int)$d->format('N') <= 5) $dates[] = $d->format('Y-m-d');
    $list = []; foreach ($cfg['pairs'] as $p) foreach ($dates as $dd) $list[] = [$p, $dd];   // pair by pair, oldest first (previous day needed)
    $total = count($list);
    $key = md5("$from|$to|$openAt|" . implode(',', $cfg['pairs']) . '|' . implode(',', $evCols));

    $state = ['key' => $key, 'i' => 0, 'files' => 0, 'missing' => 0, 'days' => 0, 'skipped' => 0, 'rows' => 0, 'prev' => null];
    if (!$reset && is_file($stateFile)) { $s = json_decode((string)file_get_contents($stateFile), true); if (is_array($s) && ($s['key'] ?? '') === $key && is_file($evFile)) $state = $s; }
    if ($state['i'] === 0) file_put_contents($evFile, implode(',', $evCols) . "\n");

    echo "LEVELS SCAN {$from} .. {$to}, open at " . sprintf('%02d:%02d', intdiv($openAt, 60), $openAt % 60) . " IST, {$total} pair-days\n";
    $t0 = time(); $out = fopen($evFile, 'a'); $stopErr = false;
    for ($i = $state['i']; $i < $total; ) {
        if (time() - $t0 >= $budget) break;
        $batch = array_slice($list, $i, $par); $bn = count($batch);
        $files = lv_fetch_many($cfg, $batch);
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
            $cur = read_day_candles($f['path'], $date); release_day_file($f);
            if (count($cur) < 20) continue;
            $prev = $state['prev'];
            $ok = $prev && $prev['pair'] === $pair && (strtotime($date) - strtotime($prev['date'])) <= 4 * 86400;
            if ($ok) {
                $st = lv_day_setup($pair, $prev['c'], $cur, $openAt);
                if ($st === null) $state['skipped']++;
                else { foreach (lv_day_events($pair, $date, $cur, $st) as $r) { fputcsv($out, $r); $state['rows']++; } $state['days']++; }
            }
            $keep = []; foreach ($cur as $c) if (lv_min($c) >= $openAt) $keep[] = ['ist' => $c['ist'], 'high' => $c['high'], 'low' => $c['low']];
            $state['prev'] = ['pair' => $pair, 'date' => $date, 'c' => $keep];
        }
        file_put_contents($stateFile, json_encode($state));
    }
    fclose($out); file_put_contents($stateFile, json_encode($state));
    $done = $state['i'] >= $total;
    printf("PROGRESS %.1f%% (%d of %d) | days tested %d, skipped %d (range < 10 pips or no data), files %d, missing %d | touch rows %d\n",
        100 * $state['i'] / max(1, $total), $state['i'], $total, $state['days'], $state['skipped'], $state['files'], $state['missing'], $state['rows']);
    echo $done ? "DONE - open levels_lab.php for the results.\n" : ($stopErr ? "STOPPED on an error (reload to retry)\n" : "PAUSED (continues automatically)\n");
    if (!$isCli && !$done && !$stopErr) { $q = $_GET; unset($q['reset']); header('Refresh: 2; url=' . strtok($_SERVER['REQUEST_URI'], '?') . '?' . http_build_query($q)); }
    exit;
endif;

// =============================================================================
// 3. CHART: one pair-day with the levels
// =============================================================================
if ($view === 'chart'):
    $pair = preg_replace('/[^A-Z]/', '', strtoupper((string)($args['pair'] ?? '')));
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($args['date'] ?? '')) ? $args['date'] : '';
    $openAt = lv_open_at($args);
    if ($pair === '' || $date === '') die('need pair=EURUSD&date=YYYY-MM-DD');
    $load = function (string $d) use ($cfg, $pair) { $f = acquire_day_file($cfg, $pair, $d); if (!$f) return null; $c = read_day_candles($f['path'], $d); release_day_file($f); return $c; };
    $cur = $load($date); $prev = null;
    for ($b = 1; $b <= 4 && $prev === null; $b++) { $pd = (new DateTime($date))->modify("-{$b} day")->format('Y-m-d'); if ((int)date('N', strtotime($pd)) <= 5) $prev = $load($pd); }
    $st = ($cur && $prev) ? lv_day_setup($pair, $prev, $cur, $openAt) : null;
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $h("$pair $date") . '</title><body style="font-family:Arial;margin:16px;max-width:1100px">';
    if (!$st) { echo '<p>No data / range below 10 pips for ' . $h("$pair $date") . '.</p>'; exit; }
    $view = array_slice($cur, $st['o']); $n = count($view);
    $lv = []; for ($k = -4; $k <= 4; $k++) $lv[$k] = $st['open'] + $k * $st['P'];
    $hi = max(max(array_column($view, 'high')), $lv[2]); $lo = min(min(array_column($view, 'low')), $lv[-2]);
    $pad = ($hi - $lo) * 0.05; $hi += $pad; $lo -= $pad;
    $W = 1080; $H = 520; $L = 70; $R = 90; $T = 14; $B = 30; $step = ($W - $L - $R) / $n; $bw = max(1, $step * 0.6);
    $x = fn($i) => $L + $i * $step + $step / 2; $y = fn($p) => $T + ($hi - $p) / ($hi - $lo) * ($H - $T - $B);
    $dec = $st['open'] < 10 ? 5 : 3;
    $s = "<svg viewBox=\"0 0 $W $H\" width=\"100%\" style=\"background:#fff;border:1px solid #ddd\" font-family=\"Arial\" font-size=\"11\">";
    foreach ($lv as $k => $p) {
        if ($p > $hi || $p < $lo) continue; $yy = $y($p);
        $col = $k === 0 ? '#444' : ($k > 0 ? '#c62828' : '#2e7d32');
        $s .= "<line x1=\"$L\" x2=\"" . ($W - $R) . "\" y1=\"$yy\" y2=\"$yy\" stroke=\"$col\" stroke-dasharray=\"" . ($k === 0 ? '' : '5,4') . "\"/>"
            . "<text x=\"" . ($W - $R + 4) . "\" y=\"" . ($yy + 4) . "\" fill=\"$col\" font-weight=\"bold\">" . ($k === 0 ? 'OPEN' : ($k > 0 ? 'T' . $k . ' up' : 'T' . (-$k) . ' dn')) . "</text>"
            . "<text x=\"" . ($L - 4) . "\" y=\"" . ($yy + 4) . "\" text-anchor=\"end\" fill=\"$col\">" . number_format($p, $dec) . "</text>";
    }
    $touched = [];
    foreach ($view as $i => $c) {
        $xx = $x($i); $col = $c['close'] > $c['open'] ? '#0a9a7b' : ($c['close'] < $c['open'] ? '#e5384a' : '#888');
        $top = $y(max($c['open'], $c['close'])); $bot = max($top + 1, $y(min($c['open'], $c['close'])));
        $s .= "<line x1=\"$xx\" x2=\"$xx\" y1=\"" . $y($c['high']) . "\" y2=\"" . $y($c['low']) . "\" stroke=\"$col\"/><rect x=\"" . ($xx - $bw / 2) . "\" y=\"$top\" width=\"$bw\" height=\"" . ($bot - $top) . "\" fill=\"$col\"/>";
        foreach ($lv as $k => $p) {
            if ($k === 0 || isset($touched[$k])) continue;
            if ($k > 0 ? $c['high'] >= $p : $c['low'] <= $p) {
                $touched[$k] = true;
                $nx = $view[$i + 1] ?? null;
                $w = $nx ? (($nx['close'] - $nx['open']) * ($k > 0 ? -1 : 1) > 0) : null;
                $s .= "<circle cx=\"$xx\" cy=\"" . $y($p) . "\" r=\"5\" fill=\"none\" stroke=\"#1565c0\" stroke-width=\"2\"/>"
                    . ($w === null ? '' : "<text x=\"$xx\" y=\"" . ($y($p) + ($k > 0 ? -9 : 17)) . "\" text-anchor=\"middle\" fill=\"" . ($w ? '#2e7d32' : '#c62828') . "\" font-weight=\"bold\">" . ($w ? 'W' : 'L') . "</text>");
            }
        }
        if ($i % 24 === 0) $s .= "<text x=\"$xx\" y=\"" . ($H - 10) . "\" text-anchor=\"middle\" fill=\"#666\">" . substr($c['ist'], 11, 5) . "</text>";
    }
    echo '<h3>' . $h($pair) . ' &nbsp; ' . $h($date) . ' &nbsp; <span style="font-weight:normal;color:#555">previous range ' . number_format($st['R'], $dec) . ' &rarr; POINTS ' . number_format($st['P'], $dec + 1) . '</span></h3>'
        . $s . '</svg><p style="color:#555;font-size:13px">Red dashed = upper targets (resistance, bet DOWN), green dashed = lower targets (support, bet UP). Blue circle = first touch; W / L = did the next candle go the reversal way.</p>'
        . '<p><a href="javascript:history.back()">&larr; back</a></p>';
    exit;
endif;

// =============================================================================
// 2. SUMMARY
// =============================================================================
$payout = max(0.1, min(2.0, (float)($args['payout'] ?? 0.8)));
$be = 1 / (1 + $payout);
$oc  = (string)($args['oc'] ?? 'n1');  if (!in_array($oc, ['a0', 'a1', 'a2', 'n1', 'n2', 'n3'], true)) $oc = 'n1';
$win = (string)($args['win'] ?? 'all'); if (!in_array($win, ['all', 'session'], true)) $win = 'all';
$ocNames = ['n1' => 'next candle after the touch (entry on candle close)', 'n2' => '2nd candle after the touch', 'n3' => '3rd candle after the touch',
            'a0' => 'entry AT the level, expiry at close of the touch candle', 'a1' => 'entry AT the level, expiry +1 candle (5-10 min)', 'a2' => 'entry AT the level, expiry +2 candles'];
$wilson = function (int $w, int $n) { if ($n <= 0) return [0, 0]; $z = 1.96; $p = $w / $n; $d = 1 + $z * $z / $n; $c = $p + $z * $z / (2 * $n);
    $m = $z * sqrt(($p * (1 - $p) + $z * $z / (4 * $n)) / $n); return [max(0, ($c - $m) / $d), min(1, ($c + $m) / $d)]; };
$fmt = fn($v) => $v === null ? '-' : number_format(100 * $v, 1) . '%';

echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Range Levels Test</title><style>
 body{font-family:Arial,Helvetica,sans-serif;margin:16px;max-width:980px;color:#222;font-size:15px}
 table{border-collapse:collapse;font-size:14px;margin:6px 0} th,td{border:1px solid #ddd;padding:4px 9px;text-align:right} th{background:#f3f3f3} td.l,th.l{text-align:left}
 .g{background:#e3f6e3} .r{background:#fbe5e5} .muted{color:#666;font-size:13px} form{background:#f4f6f8;border:1px solid #dde;padding:10px;border-radius:8px}
 .verdict{border-radius:10px;padding:14px;margin:14px 0;font-size:17px} .no{background:#fdecea;border:2px solid #e57373} .yes{background:#e8f5e9;border:2px solid #66bb6a} .maybe{background:#fff8e1;border:2px solid #ffca28}
 a{color:#1565c0}</style></head><body><h2>Do the daily range levels work as support / resistance?</h2>
 <p class="muted">Read-only. Levels = day open &plusmn; 1..4 &times; POINTS from your sheet (POINTS = ROUNDDOWN(previous range) &divide; 2, JPY &divide; 4).</p>';

if (!is_file($evFile)) { echo '<p>No touch file yet. Run <a href="?view=scan&amp;budget=30&amp;reset=1">levels_lab.php?view=scan&amp;budget=30&amp;reset=1</a> first (about 15-20 minutes for all pairs, it continues by itself).</p></body></html>'; exit; }

// ---- load
$fh = fopen($evFile, 'r'); $hdr = fgetcsv($fh, 0, ',', '"', ''); $ix = array_flip($hdr);
// streamed: one row at a time (a full scan has ~1.3 million rows - never hold them all in memory)
$agg = []; $byYear = []; $examples = []; $nDays = 0;
$split = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($args['split'] ?? '')) ? $args['split'] : '2021-07-01';   // same old/new split as the SQL checks
$ncol = count($hdr);
while (($d = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    if (count($d) !== $ncol) continue;
    $kind = $d[$ix['kind']]; $side = (int)$d[$ix['side']]; $mult = (float)$d[$ix['mult']];
    if ($kind === 'real' && $side > 0 && $mult == 1.0) $nDays++;            // exactly one such row per tested pair-day
    $grp = $kind === 'rand' ? 'rand' : $kind . '|' . ($side > 0 ? 'up' : 'dn') . '|' . $mult;
    $agg[$grp] = $agg[$grp] ?? ['days' => 0, 'n' => 0, 'w' => 0, 'l' => 0, 'n1' => 0, 'w1' => 0, 'n2' => 0, 'w2' => 0];
    $agg[$kind . '|all'] = $agg[$kind . '|all'] ?? ['days' => 0, 'n' => 0, 'w' => 0, 'l' => 0, 'n1' => 0, 'w1' => 0, 'n2' => 0, 'w2' => 0];
    foreach ([$grp, $kind . '|all'] as $g) $agg[$g]['days']++;
    $touch = $d[$ix['touch']];
    if ($touch === '') continue;
    if ($win === 'session') { $m = (int)substr($touch, 0, 2) * 60 + (int)substr($touch, 3, 2); if ($m < 12 * 60 + 50 || $m > 21 * 60) continue; }
    $v = (int)$d[$ix[$oc]]; if ($v < 0) continue;
    foreach ([$grp, $kind . '|all'] as $g) {
        $agg[$g]['n']++; if ($v === 1) $agg[$g]['w']++; if ($v === 0) $agg[$g]['l']++;
        if ($d[1] < $split) { $agg[$g]['n1']++; if ($v === 1) $agg[$g]['w1']++; } else { $agg[$g]['n2']++; if ($v === 1) $agg[$g]['w2']++; }
    }
    if ($kind === 'real') {
        $y = substr($d[1], 0, 4); $byYear[$y] = $byYear[$y] ?? [0, 0]; $byYear[$y][0]++; if ($v === 1) $byYear[$y][1]++;
        $examples[] = [$d[0], $d[1], $side, $mult, $touch, $v];
        if (count($examples) > 60) array_shift($examples);                 // keep only the newest ones
    }
}
fclose($fh);
ksort($byYear);
$rate = fn($a) => $a && $a['n'] ? $a['w'] / $a['n'] : null;
$brk  = fn($a) => $a && $a['n'] ? $a['l'] / $a['n'] : null;

// ---- form
$opt = function ($name, $vals, $cur) use ($h) { $o = "<select name=\"$name\" onchange=\"this.form.submit()\">"; foreach ($vals as $k => $v) $o .= '<option value="' . $h($k) . '"' . ($k === $cur ? ' selected' : '') . '>' . $h($v) . '</option>'; return $o . '</select>'; };
echo '<form method="get">Trade: ' . $opt('oc', $ocNames, $oc) . ' &nbsp; Hours: ' . $opt('win', ['all' => 'all day', 'session' => 'only 12:50-21:00 IST'], $win)
   . ' &nbsp; Payout <input name="payout" value="' . $h($payout) . '" size="4"> <button>Update</button></form>';
echo '<p class="muted">' . number_format($nDays) . ' pair-days tested. Old / new split at ' . $h($split) . '. Break-even at payout ' . $h($payout) . ' = <b>' . $fmt($be) . '</b>.</p>';

// ---- verdict
$R = $agg['real|all'] ?? null; $C = $agg['half|all'] ?? null; $X = $agg['rand|all'] ?? null;
$rr = $rate($R); $rc = $rate($C); $rx = $rate($X); $rb = $brk($R);
if ($R && $C && $R['n'] >= 100 && $C['n'] > 0) {
    [$lo, $hi] = $wilson($R['w'], $R['n']);
    $o1 = $R['n1'] ? $R['w1'] / $R['n1'] : 0; $o2 = $R['n2'] ? $R['w2'] / $R['n2'] : 0;
    $diff = $rr - $rc; $seD = sqrt($rr * (1 - $rr) / $R['n'] + $rc * (1 - $rc) / max(1, $C['n']));
    if ($lo > $be && $o1 >= $be && $o2 >= $be && $diff > 2 * $seD) { $cls = 'yes'; $msg = '<b>Promising</b>: price reverses at your levels more than break-even, in old and new years, and more than at control levels.'; }
    elseif ($rb !== null && $rb > $be && $wilson($R['l'], $R['n'])[0] > $be) { $cls = 'maybe'; $msg = '<b>The levels BREAK more often than they hold</b> - a breakout bet would be the one to check, not a reversal.'; }
    elseif ($diff > 2 * $seD) { $cls = 'maybe'; $msg = 'Price reacts at your levels a little more than at random levels, but <b>not enough to beat the payout</b>.'; }
    else { $cls = 'no'; $msg = '<b>NO - the levels do not act as support / resistance.</b> Price reverses there about as often as at any other level.'; }
    echo "<div class=\"verdict $cls\">$msg<br><span style=\"font-size:15px\">Reversal win rate at your levels <b>" . $fmt($rr) . '</b> (' . $R['w'] . ' of ' . $R['n'] . ', 95% ' . $fmt($lo) . '-' . $fmt($hi) . ')'
       . ' &nbsp;|&nbsp; control levels ' . $fmt($rc) . ' &nbsp;|&nbsp; random levels ' . $fmt($rx) . ' &nbsp;|&nbsp; break-even ' . $fmt($be) . '</span></div>';
}

// ---- per level table
echo '<h3>Each level (reversal bet: sell at the upper targets, buy at the lower targets)</h3><table><tr><th class="l">level</th><th>days touched</th><th>touches</th><th>reversal wins</th><th>reversal win rate</th><th>95% range</th><th>old</th><th>new</th><th>breakout win rate</th><th>control level next to it</th></tr>';
foreach (['up', 'dn'] as $sd) for ($k = ($sd === 'up' ? 4 : 1); $sd === 'up' ? $k >= 1 : $k <= 4; $sd === 'up' ? $k-- : $k++) {
    $a = $agg["real|$sd|" . (float)$k] ?? null; if (!$a) continue;
    $p = $rate($a); [$lo, $hi] = $wilson($a['w'], $a['n']);
    $ctl = $agg["half|$sd|" . ($k - 0.5)] ?? null;
    echo '<tr class="' . ($p !== null && $lo > $be ? 'g' : '') . '"><td class="l">TARGET-' . $k . ' ' . ($sd === 'up' ? 'up (resistance, sell)' : 'down (support, buy)') . '</td>'
       . '<td>' . $fmt($a['days'] ? $a['n'] / $a['days'] : null) . '</td><td>' . $a['n'] . '</td><td>' . $a['w'] . '</td><td><b>' . $fmt($p) . '</b></td><td>' . $fmt($lo) . '-' . $fmt($hi) . '</td>'
       . '<td>' . $fmt($a['n1'] ? $a['w1'] / $a['n1'] : null) . '</td><td>' . $fmt($a['n2'] ? $a['w2'] / $a['n2'] : null) . '</td><td>' . $fmt($brk($a)) . '</td><td>' . $fmt($rate($ctl)) . ' <span class="muted">(' . ($k - 0.5) . '&times;)</span></td></tr>';
}
echo '</table><p class="muted">"days touched" = share of days on which price reached the level. Breakout win rate = betting that price continues through the level. Ties (close exactly at entry / doji) lose both bets.</p>';

if ($byYear) {
    echo '<h3>Your levels by year</h3><table><tr><th class="l">year</th>'; foreach ($byYear as $y => $_) echo "<th>$y</th>"; echo '</tr><tr><td class="l">reversal win rate</td>';
    foreach ($byYear as $v) { $p = $v[1] / $v[0]; echo '<td class="' . ($p >= $be ? 'g' : '') . '">' . $fmt($p) . '</td>'; } echo '</tr></table>';
}

echo '<h3>Examples (open a chart to see the levels)</h3><table><tr><th class="l">date</th><th class="l">pair</th><th class="l">level</th><th>touch (IST)</th><th>result</th><th></th></tr>';
foreach (array_slice(array_reverse($examples), 0, 15) as [$p, $dt, $sd, $m, $t, $v])
    echo '<tr><td class="l">' . $h($dt) . '</td><td class="l">' . $h($p) . '</td><td class="l">TARGET-' . (int)$m . ($sd > 0 ? ' up' : ' down') . '</td><td>' . $h($t) . '</td><td>' . ($v === 1 ? 'WIN' : ($v === 0 ? 'lose' : 'tie')) . '</td>'
       . '<td><a target="_blank" href="?view=chart&amp;pair=' . urlencode($p) . '&amp;date=' . urlencode($dt) . '">chart</a></td></tr>';
echo '</table><p class="muted">Several levels touched by the same big candle share one outcome, so neighbouring rows are not fully independent; the control and random columns have the same effect, so the comparison stays fair.</p></body></html>';

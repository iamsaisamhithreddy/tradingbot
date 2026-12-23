<?php
// =============================================================================
// UPGRADE V2 - NEWS MIXED-RULE LAB          (READ-ONLY: writes nothing to the database)
//
// Question: the star rating says how important a news item is for the economy, not how much it moves a 5-minute
// candle on a given pair (e.g. "USD Crude Oil Inventories" is 3 stars but its candle is ~1.0x normal on EURUSD).
// Should news that is USUALLY calm by the next candle on that pair only block the news candle (like 1 star),
// while every other news keeps the fixed 5 / 8 candle wait?
//
// Five news rules are run on exactly the same signals (every other strategy rule is identical, same core.php):
//   OLD     fixed: 1 star = news candle only, 2 stars = 5 candles, 3 stars = 8 candles   (what you trade today)
//   CALM    measured: wait until that news is usually <= 1.3x normal on that pair     (the previous lab)
//   MIX-A   calm by the next candle  -> news candle only;   otherwise OLD fixed wait
//   MIX-B   like MIX-A, but the news candle itself must also be small (<= &xmax, default 1.5x normal)
//   MIX-BL  like MIX-B, and news that needs LONGER than the fixed wait gets the longer wait (e.g. 9 instead of 8)
//
// "Calm by the next candle" / "news candle size" come from EARLIER releases of that news on that pair only
// (walk-forward, no peeking). With fewer than &min=8 earlier releases the news keeps the OLD fixed wait in every rule.
//
//   upgrade_v2/news_mixed_lab.php?view=scan&budget=30&reset=1     1. scan (keep the tab open, continues by itself)
//   upgrade_v2/news_mixed_lab.php                                2. results
//   CLI: php news_mixed_lab.php view=scan budget=600 reset=1
// =============================================================================
ini_set('display_errors', 1);
error_reporting(E_ALL);
ini_set('memory_limit', '1024M');

$cfg = require __DIR__ . '/config.php';
require_once __DIR__ . '/source.php';
require_once __DIR__ . '/engine.php';

$isCli = php_sapi_name() === 'cli';
$args  = $isCli ? (function () { parse_str(implode('&', array_slice($GLOBALS['argv'], 1)), $a); return $a; })() : $_GET;
$view  = ($args['view'] ?? '') === 'scan' ? 'scan' : 'sum';
$h     = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

const NM_K      = 10;      // candles measured after the release
const NM_BEFORE = 12;      // candles before the release = "normal"
const NM_CALM   = 1.3;     // calm = back to <= 1.3x normal
const NM_RULES  = ['old' => 'OLD fixed 1/5/8', 'calm' => 'CALM measured', 'mixa' => 'MIX-A calm next candle',
                   'mixb' => 'MIX-B calm + small news candle', 'mixbl' => 'MIX-BL MIX-B + longer wait if needed'];
$csvFile   = __DIR__ . '/news_mixed_events.csv';
$stateFile = __DIR__ . '/news_mixed_state.json';
$calmFile  = __DIR__ . '/news_mixed_table.json';
$cols = array_merge(['pair', 'sig', 'dir', 'case'], array_keys(NM_RULES), ['news']);

function nm_class(array $ev): string
{
    if ($ev['result'] === 'win') return $ev['reason'] === 'Direct Win' ? 'D' : 'M';
    if ($ev['result'] === 'loss') return 'L';
    return $ev['result'] === 'pending' ? 'P' : 'N';
}

function nm_fixed(int $imp): int { return $imp >= 3 ? 8 : ($imp === 2 ? 5 : 1); }

// measured calm length + average news-candle size for news $key from EARLIER days, or null (not enough history)
function nm_measure(array $acc, string $key, int $minRel): ?array
{
    if (!isset($acc[$key]) || $acc[$key]['n'] < $minRel) return null;
    $a = $acc[$key]; $len = NM_K;
    for ($k = 1; $k <= NM_K; $k++) {
        if (($a['c'][$k] ?? 0) > 0 && $a['s'][$k] / $a['c'][$k] <= NM_CALM) { $len = $k; break; }
    }
    $x0 = ($a['c'][0] ?? 0) > 0 ? $a['s'][0] / $a['c'][0] : 99.0;
    return ['len' => $len, 'x0' => $x0, 'n' => $a['n']];
}

// cooldown length (candles) each rule gives one news item
function nm_rule_len(string $rule, int $imp, ?array $m, float $xmax): int
{
    $f = nm_fixed($imp);
    if ($m === null || $rule === 'old') return $f;
    $calmNext = $m['len'] <= 1;
    switch ($rule) {
        case 'calm':  return $m['len'];
        case 'mixa':  return $calmNext ? 1 : $f;
        case 'mixb':  return ($calmNext && $m['x0'] <= $xmax) ? 1 : $f;
        case 'mixbl': return ($calmNext && $m['x0'] <= $xmax) ? 1 : max($f, $m['len']);
    }
    return $f;
}

function nm_profile(array $candles, array $idx, int $ts): ?array
{
    $t0 = $ts - ($ts % 300);
    $after = [];
    for ($k = 0; $k <= NM_K; $k++) { $j = $idx[$t0 + $k * 300] ?? null; if ($j === null) break; $after[] = $candles[$j]; }
    if (count($after) < 7) return null;
    $sum = 0.0; $nb = 0;
    for ($k = 1; $k <= NM_BEFORE; $k++) { $j = $idx[$t0 - $k * 300] ?? null; if ($j === null) continue; $sum += $candles[$j]['high'] - $candles[$j]['low']; $nb++; }
    if ($nb < 6) return null;
    $normal = $sum / $nb; if ($normal <= 0) return null;
    $p = [];
    foreach ($after as $k => $c) $p[$k] = ($c['high'] - $c['low']) / $normal;
    return $p;
}

function nm_fetch_many(array $cfg, array $batch): array
{
    $out = array_fill(0, count($batch), false);
    if (!is_dir($cfg['temp_dir'])) @mkdir($cfg['temp_dir'], 0755, true);
    $mh = curl_multi_init(); $hs = [];
    foreach ($batch as $k => [$pair, $date]) {
        if (is_local_day($date)) { $out[$k] = acquire_day_file($cfg, $pair, $date); continue; }
        $name = "FX_{$pair}-{$date}.csv"; $year = substr($date, 0, 4);
        $url = "https://raw.githubusercontent.com/{$cfg['github_owner']}/{$cfg['repo_prefix']}{$year}/{$cfg['branch']}/{$pair}/{$name}";
        $tmp = $cfg['temp_dir'] . '/nm_' . $name . '.' . getmypid() . '.' . $k; $fh = fopen($tmp, 'wb'); if (!$fh) continue;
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
    require dirname(__DIR__) . '/db.php';                  // provides $conn - only SELECTs below
    mysqli_report(MYSQLI_REPORT_OFF);
    $budget = max(5, (int)($args['budget'] ?? 30));
    $par    = max(1, min(24, (int)($args['par'] ?? 10)));
    $minRel = max(1, min(100, (int)($args['min'] ?? 8)));
    $xmax   = max(1.0, min(5.0, (float)($args['xmax'] ?? 1.5)));
    $reset  = ($args['reset'] ?? '0') === '1';
    $IST    = new DateTimeZone('Asia/Kolkata');
    $ruleKeys = array_keys(NM_RULES);

    $list = [];
    $q = "SELECT p.pair_name, DATE(p.signal_generation_ist) AS d FROM prediction_trade_data p
          WHERE p.signal_generation_ist IS NOT NULL GROUP BY p.pair_name, DATE(p.signal_generation_ist) ORDER BY d, p.pair_name";
    if ($res = $conn->query($q)) { while ($x = $res->fetch_row()) $list[] = [strtoupper(str_replace(['/', '_', ' '], '', $x[0])), $x[1]]; $res->free(); }
    else die("Cannot read prediction_trade_data: {$conn->error}\n");
    $total = count($list);
    if ($total === 0) die("No stored signals.\n");
    $key = md5(implode(',', $cols) . "|{$minRel}|{$xmax}|{$total}|" . $list[0][1] . '|' . $list[$total - 1][1]);

    $state = ['key' => $key, 'i' => 0, 'rows' => 0, 'files' => 0, 'missing' => 0, 'acc' => [], 'xmax' => $xmax, 'min' => $minRel];
    if (!$reset && is_file($stateFile)) { $s = json_decode((string)file_get_contents($stateFile), true); if (is_array($s) && ($s['key'] ?? '') === $key && is_file($csvFile)) $state = $s; }
    if ($state['i'] === 0) { file_put_contents($csvFile, implode(',', $cols) . "\n"); $state['acc'] = []; }
    $acc = $state['acc'];

    $newsFor = function (string $date) use ($conn, $IST) {
        $st = $conn->prepare("SELECT event_name, impact, event_date, event_time FROM economic_events WHERE event_date = ?");
        if (!$st) return [];
        $st->bind_param('s', $date); $st->execute(); $st->bind_result($name, $impact, $evDate, $evTime); $out = [];
        while ($st->fetch()) {
            $raw = trim((string)$evTime); $str = (strlen($raw) <= 8) ? $evDate . ' ' . $raw : $raw;
            try { $dt = new DateTime($str, $IST); } catch (Exception $e) { continue; }
            if ($dt->format('H:i:s') === '00:00:00') continue;
            $out[] = ['name' => trim((string)$name), 'impact' => (int)$impact, 'time' => $dt->getTimestamp()];
        }
        $st->close(); return $out;
    };

    echo "NEWS MIXED SCAN: {$total} pair-days with stored signals (min {$minRel} earlier releases, small news candle <= {$xmax}x)\n";
    $t0 = time(); $out = fopen($csvFile, 'a'); $stopErr = false; $newsDate = null; $news = [];
    for ($i = $state['i']; $i < $total; ) {
        if (time() - $t0 >= $budget) break;
        $batch = array_slice($list, $i, $par); $bn = count($batch);
        $files = nm_fetch_many($cfg, $batch);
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

            // one news list per rule; every item carries an explicit 'cd' so mixed candles (calm + big news) use the max
            $meas = []; $lists = array_fill_keys($ruleKeys, []);
            foreach ($news as $ni => $nw) {
                $m = nm_measure($acc, $nw['name'] . '|' . $pair, $minRel); $meas[$ni] = $m;
                foreach ($ruleKeys as $rk)
                    $lists[$rk][] = ['impact' => $nw['impact'], 'time' => $nw['time'], 'cd' => nm_rule_len($rk, $nw['impact'], $m, $xmax)];
            }
            $by = [];
            foreach ($ruleKeys as $rk) {
                $r = scan_day($cfg, $pair, $date, $candles, $lists[$rk], true);
                foreach ($r['signals'] as $sg) $by[$sg['alert_time']][$rk] = $sg;
            }
            $sessionEnd = (new DateTime("{$date} {$cfg['session_end']}", $IST))->getTimestamp();
            foreach ($by as $at => $sgs) {
                if (count($sgs) !== count($ruleKeys)) continue;         // signal detection never depends on news; safety only
                $row = [$pair, (new DateTime('@' . $at))->setTimezone($IST)->format('Y-m-d H:i:s'), $sgs['old']['direction'], $sgs['old']['case']];
                $endT = $at;
                foreach ($ruleKeys as $rk) {
                    $row[] = nm_class($sgs[$rk]['eval']);
                    $endT = max($endT, (int)($sgs[$rk]['eval']['time'] ?? $sgs[$rk]['eval']['result_time'] ?? $sessionEnd));
                }
                // news that could have touched this signal: from 40 min before the alert to the latest decision
                $nl = [];
                foreach ($news as $ni => $nw) {
                    if ($nw['impact'] <= 0 || $nw['time'] < $at - 2400 || $nw['time'] > $endT + 299) continue;
                    $m = $meas[$ni];
                    $nl[] = str_replace(['~', ';'], ' ', $nw['name']) . '~' . $nw['impact'] . '~' . ($m ? $m['len'] : '') . '~' . ($m ? round($m['x0'], 2) : '');
                }
                $row[] = implode(';', $nl);
                fputcsv($out, $row);
                $state['rows']++;
            }

            // learn from this day's releases (used from the next day on)
            $idx = []; foreach ($candles as $k => $c) $idx[$c['time']] = $k;
            $seen = [];
            foreach ($news as $nw) {
                $k2 = $nw['name'] . '|' . $pair; $t5 = $nw['time'] - ($nw['time'] % 300);
                if (isset($seen[$k2][$t5])) continue; $seen[$k2][$t5] = true;
                $p = nm_profile($candles, $idx, $nw['time']); if ($p === null) continue;
                if (!isset($acc[$k2])) $acc[$k2] = ['n' => 0, 'imp' => $nw['impact'], 's' => array_fill(0, NM_K + 1, 0.0), 'c' => array_fill(0, NM_K + 1, 0)];
                $acc[$k2]['n']++; $acc[$k2]['imp'] = max($acc[$k2]['imp'], $nw['impact']);
                foreach ($p as $k => $x) { $acc[$k2]['s'][$k] += $x; $acc[$k2]['c'][$k]++; }
            }
        }
        $state['acc'] = $acc;
        file_put_contents($stateFile, json_encode($state));
    }
    fclose($out); $state['acc'] = $acc; file_put_contents($stateFile, json_encode($state));
    $done = $state['i'] >= $total;
    if ($done) {
        $tab = [];
        foreach ($acc as $k2 => $a) {
            [$nm2, $pr] = explode('|', $k2, 2); $m = nm_measure($acc, $k2, 1);
            $tab[] = ['name' => $nm2, 'pair' => $pr, 'imp' => $a['imp'], 'n' => $a['n'], 'calm' => $m['len'], 'x0' => round($m['x0'], 2)];
        }
        file_put_contents($calmFile, json_encode(['min' => $minRel, 'xmax' => $xmax, 'rows' => $tab]));
    }
    printf("PROGRESS %.1f%% (%d of %d) | signals compared %d (saved to news_mixed_events.csv, NOT the database) | candle files %d, missing %d | news/pair measured %d\n",
        100 * $state['i'] / $total, $state['i'], $total, $state['rows'], $state['files'], $state['missing'], count($acc));
    echo $done ? "DONE - open news_mixed_lab.php for the results.\n" : ($stopErr ? "STOPPED on an error (reload to retry)\n" : "PAUSED (continues automatically)\n");
    if (!$isCli && !$done && !$stopErr) { $q2 = $_GET; unset($q2['reset']); header('Refresh: 2; url=' . strtok($_SERVER['REQUEST_URI'], '?') . '?' . http_build_query($q2)); }
    exit;
endif;

// =============================================================================
// 2. RESULTS
// =============================================================================
$payout = max(0.1, min(2.0, (float)($args['payout'] ?? 0.8)));
$mult   = isset($args['mtg']) && (float)$args['mtg'] > 0 ? (float)$args['mtg'] : (1 + $payout) / $payout;
$split  = (isset($args['split']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $args['split'])) ? $args['split'] : '2021-07-01';
$only   = isset($args['rule'], NM_RULES[$args['rule']]) ? $args['rule'] : 'mixb';
$fmt    = fn($v) => $v === null ? '-' : number_format(100 * $v, 1) . '%';
$sg     = fn($v) => sprintf('%+.1f', $v);
$R      = array_keys(NM_RULES);
$pnl    = fn(string $c) => $c === 'D' ? $payout : ($c === 'M' ? $mult * $payout - 1 : ($c === 'L' ? -(1 + $mult) : 0.0));
$pnlD   = fn(string $c) => $c === 'D' ? $payout : (($c === 'M' || $c === 'L') ? -1.0 : 0.0);   // no MTG: one bet only
$isT    = fn(string $c) => $c === 'D' || $c === 'M' || $c === 'L';

echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>News Mixed Rule Test</title><style>
 body{font-family:Arial,Helvetica,sans-serif;margin:16px;max-width:1150px;color:#222;font-size:15px}
 table{border-collapse:collapse;font-size:13.5px;margin:6px 0} th,td{border:1px solid #ddd;padding:4px 8px;text-align:right} th{background:#f3f3f3} td.l,th.l{text-align:left}
 .g{background:#e3f6e3} .r{background:#fbe5e5} .muted{color:#666;font-size:13px} form{background:#f4f6f8;border:1px solid #dde;padding:10px;border-radius:8px}
 .verdict{border-radius:10px;padding:12px 14px;margin:8px 0;font-size:15px} .no{background:#fdecea;border:2px solid #e57373} .yes{background:#e8f5e9;border:2px solid #66bb6a} .meh{background:#fff8e1;border:2px solid #ffb300}
 .scroll{overflow-x:auto}
</style></head><body><h2>News wait: which rule is best? (fixed vs calm vs mixed)</h2>
<p class="muted">Read-only. All five rules run on the same signals with the same strategy rules; only the news wait differs. Measurements use earlier releases only (walk-forward). <b>Verdicts are judged on TOTAL profit</b>, not profit per trade.</p>';
if (!is_file($csvFile)) { echo '<p>No data yet. Run <a href="?view=scan&amp;budget=30&amp;reset=1">news_mixed_lab.php?view=scan&amp;budget=30&amp;reset=1</a> first (keep the tab open, it continues by itself).</p></body></html>'; exit; }
$st = is_file($stateFile) ? json_decode((string)file_get_contents($stateFile), true) : [];
if (!is_file($calmFile) || filemtime($calmFile) < filemtime($csvFile) - 5) echo '<p class="r" style="padding:8px">Scan not finished yet (' . (int)($st['i'] ?? 0) . ' pair-days done) - numbers below are partial. <a href="?view=scan&amp;budget=30">Continue the scan</a>.</p>';
echo '<form method="get">Payout <input name="payout" value="' . $h($payout) . '" size="4"> &nbsp; MTG1 stake &times; <input name="mtg" value="' . $h(round($mult, 3)) . '" size="5"> &nbsp; Old / new split <input name="split" value="' . $h($split) . '" size="10">'
   . ' &nbsp; Detail rule <select name="rule">' . implode('', array_map(fn($k) => '<option value="' . $k . '"' . ($k === $only ? ' selected' : '') . '>' . $h(NM_RULES[$k]) . '</option>', $R)) . '</select> <button>Update</button>'
   . '<div class="muted">MTG1 stake ' . number_format($mult, 2) . '&times;: Direct win +' . $h($payout) . ', MTG1 win ' . $sg($mult * $payout - 1) . ', loss ' . $sg(-(1 + $mult)) . '. Default stake (1+payout)/payout makes an MTG1 win net the same as a Direct win. Scan settings: min ' . (int)($st['min'] ?? 8) . ' earlier releases, small news candle &le; ' . $h($st['xmax'] ?? 1.5) . '&times; normal.</div></form>';

// ---- read all rows once
$rows = []; $fh = fopen($csvFile, 'r'); $hdr = fgetcsv($fh, 0, ',', '"', ''); $ix = array_flip($hdr);
while (($d = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    if (count($d) !== count($hdr)) continue;
    $r = ['pair' => $d[$ix['pair']], 'sig' => $d[$ix['sig']], 'dir' => $d[$ix['dir']], 'case' => $d[$ix['case']], 'news' => $d[$ix['news']]];
    foreach ($R as $k) $r[$k] = $d[$ix[$k]];
    if (in_array('P', array_map(fn($k) => $r[$k], $R), true)) continue;
    $rows[] = $r;
}
fclose($fh);
$n = count($rows);

// ---- aggregates
$agg = fn() => ['D' => 0, 'M' => 0, 'L' => 0, 'N' => 0, 'pnl' => 0.0, 'pnlD' => 0.0];
$tot = []; $half = []; $year = []; $dsum = []; $dsq = []; $bucket = []; $byNews = [];
foreach ($R as $k) { $tot[$k] = $agg(); $half[$k] = [$agg(), $agg()]; $dsum[$k] = 0.0; $dsq[$k] = 0.0;
    $bucket[$k] = ['new' => [0, 0.0, 0, 0], 'gone' => [0, 0.0, 0, 0], 'chg' => [0, 0.0, 0, 0]]; }
foreach ($rows as $r) {
    $y = substr($r['sig'], 0, 4); $p = $r['sig'] < $split ? 0 : 1;
    foreach ($R as $k) {
        $c = $r[$k]; $v = $pnl($c); $vD = $pnlD($c);
        $tot[$k][$c]++;     $tot[$k]['pnl'] += $v;     $tot[$k]['pnlD'] += $vD;
        $half[$k][$p][$c]++; $half[$k][$p]['pnl'] += $v; $half[$k][$p]['pnlD'] += $vD;
        if (!isset($year[$y][$k])) $year[$y][$k] = $agg();
        $year[$y][$k][$c]++; $year[$y][$k]['pnl'] += $v; $year[$y][$k]['pnlD'] += $vD;
        if ($k === 'old') continue;
        $o = $r['old']; $dv = $v - $pnl($o); $dsum[$k] += $dv; $dsq[$k] += $dv * $dv;
        if ($o === $c) continue;
        $b = !$isT($o) ? 'new' : (!$isT($c) ? 'gone' : 'chg');
        $bucket[$k][$b][0]++; $bucket[$k][$b][1] += $dv;
        if ($c === 'D' || $c === 'M') $bucket[$k][$b][2]++; elseif ($c === 'L') $bucket[$k][$b][3]++;
        elseif ($o === 'D' || $o === 'M') $bucket[$k][$b][2]++; else $bucket[$k][$b][3]++;   // 'gone': counts what was lost
        // attribute to every news item near the signal (one signal can count under several news)
        foreach (array_filter(explode(';', $r['news'])) as $item) {
            [$nn, $ni] = array_pad(explode('~', $item), 2, '');
            $kk = $nn . '|' . $ni;
            if (!isset($byNews[$kk][$k])) $byNews[$kk][$k] = [0, 0.0];
            $byNews[$kk][$k][0]++; $byNews[$kk][$k][1] += $dv;
        }
    }
}
$stat = function (array $a) { $tr = $a['D'] + $a['M'] + $a['L'];
    return ['tr' => $tr, 'wr' => $tr ? ($a['D'] + $a['M']) / $tr : null, 'dr' => $tr ? $a['D'] / $tr : null, 'ev' => $tr ? $a['pnl'] / $tr : null]; };

// ---- 1. totals
echo '<h3>1. Totals on the same ' . number_format($n) . ' signals</h3><div class="scroll"><table><tr><th class="l">rule</th><th>trades</th><th>Direct</th><th>MTG1</th><th>Loss</th><th>not formed</th><th>win %</th><th>Direct %</th><th>EV / trade</th><th>TOTAL profit (with MTG1)</th><th>vs OLD</th><th>total profit, no MTG</th><th>vs OLD</th></tr>';
foreach ($R as $k) { $a = $tot[$k]; $s = $stat($a); $dd = $a['pnl'] - $tot['old']['pnl']; $ddD = $a['pnlD'] - $tot['old']['pnlD'];
    echo '<tr><td class="l"><b>' . $h(NM_RULES[$k]) . '</b></td><td>' . $s['tr'] . '</td><td>' . $a['D'] . '</td><td>' . $a['M'] . '</td><td>' . $a['L'] . '</td><td>' . $a['N'] . '</td><td>' . $fmt($s['wr']) . '</td><td>' . $fmt($s['dr']) . '</td><td>' . ($s['ev'] === null ? '-' : sprintf('%+.3f', $s['ev'])) . '</td>'
       . '<td><b>' . $sg($a['pnl']) . '</b></td><td class="' . ($k === 'old' ? '' : ($dd > 0 ? 'g' : 'r')) . '">' . ($k === 'old' ? '-' : $sg($dd)) . '</td><td>' . $sg($a['pnlD']) . '</td><td class="' . ($k === 'old' ? '' : ($ddD > 0 ? 'g' : 'r')) . '">' . ($k === 'old' ? '-' : $sg($ddD)) . '</td></tr>'; }
echo '</table></div>';

// ---- 2. verdicts
echo '<h3>2. Verdict per rule (vs OLD)</h3>';
$years = array_keys($year); sort($years);
foreach ($R as $k) { if ($k === 'old') continue;
    $dd = $tot[$k]['pnl'] - $tot['old']['pnl'];
    $h0 = $half[$k][0]['pnl'] - $half['old'][0]['pnl']; $h1 = $half[$k][1]['pnl'] - $half['old'][1]['pnl'];
    $yw = 0; $yn = 0; foreach ($years as $y) { $d1 = $year[$y][$k]['pnl'] - $year[$y]['old']['pnl']; if (abs($d1) < 1e-9) continue; $yn++; if ($d1 > 0) $yw++; }
    $z = $dsq[$k] > 0 ? $dsum[$k] / sqrt($dsq[$k]) : 0.0;
    $cls = ($dd > 0 && $h0 > 0 && $h1 > 0 && $yn && $yw / $yn >= 0.6 && $z >= 2) ? 'yes' : ($dd > 0 ? 'meh' : 'no');
    $txt = $cls === 'yes' ? 'Better: more total profit overall, in both halves, in most years, and unlikely to be luck.'
         : ($cls === 'meh' ? 'More total profit overall, but it fails at least one check below, so it could be luck.' : 'Not better: less total profit than OLD.');
    echo '<div class="verdict ' . $cls . '"><b>' . $h(NM_RULES[$k]) . ':</b> ' . $txt . '<br><span style="font-size:13.5px">Total ' . $sg($dd) . ' &nbsp;|&nbsp; before ' . $h($split) . ': ' . $sg($h0) . ' &nbsp;|&nbsp; from ' . $h($split) . ': ' . $sg($h1)
       . ' &nbsp;|&nbsp; better in ' . $yw . ' of ' . $yn . ' years &nbsp;|&nbsp; z = ' . sprintf('%.2f', $z) . ' (2 or more = unlikely to be luck)</span></div>'; }

// ---- 3. where the difference comes from
echo '<h3>3. Where each difference comes from (vs OLD)</h3><div class="scroll"><table><tr><th class="l">rule</th><th class="l">bucket</th><th>signals</th><th>wins</th><th>losses</th><th>profit change</th></tr>';
$bn = ['new' => 'NEW trades (OLD: not formed)', 'gone' => 'LOST trades (now not formed) - wins / losses lost', 'chg' => 'CHANGED result (trade in both)'];
foreach ($R as $k) { if ($k === 'old') continue; foreach ($bn as $b => $lab) { $x = $bucket[$k][$b];
    echo '<tr><td class="l">' . $h(NM_RULES[$k]) . '</td><td class="l">' . $lab . '</td><td>' . $x[0] . '</td><td>' . $x[2] . '</td><td>' . $x[3] . '</td><td class="' . ($x[1] > 0 ? 'g' : ($x[1] < 0 ? 'r' : '')) . '">' . $sg($x[1]) . '</td></tr>'; } }
echo '</table></div><p class="muted">NEW trades: win rate = wins / (wins + losses). CHANGED: "wins" = signals now a win, "losses" = signals now a loss.</p>';

// ---- 4. year by year
echo '<h3>4. Total profit per year (with MTG1)</h3><div class="scroll"><table><tr><th class="l">year</th>';
foreach ($R as $k) echo '<th>' . $h(strtoupper($k)) . '</th>';
echo '<th>OLD Direct %</th></tr>';
foreach ($years as $y) { echo '<tr><td class="l">' . $y . '</td>';
    foreach ($R as $k) { $v = $year[$y][$k]['pnl']; $d1 = $v - $year[$y]['old']['pnl'];
        echo '<td class="' . ($k === 'old' || abs($d1) < 1e-9 ? '' : ($d1 > 0 ? 'g' : 'r')) . '">' . $sg($v) . '</td>'; }
    echo '<td>' . $fmt($stat($year[$y]['old'])['dr']) . '</td></tr>'; }
echo '</table></div><p class="muted">Green / red = better / worse than OLD in that year.</p>';

// ---- 5. per news
echo '<h3>5. Which news drives the difference</h3><p class="muted">Profit change vs OLD from signals whose result changed, per news item found near the signal (40 min before the alert up to the decision). A signal near two news items counts under both. Sorted by the detail rule (' . $h(NM_RULES[$only]) . ').</p>';
uasort($byNews, fn($a, $b) => abs($b[$only][1] ?? 0) <=> abs($a[$only][1] ?? 0));
echo '<div class="scroll"><table><tr><th class="l">news</th><th>stars</th>';
foreach ($R as $k) if ($k !== 'old') echo '<th>' . strtoupper($k) . ' changed</th><th>' . strtoupper($k) . ' profit</th>';
echo '</tr>';
foreach (array_slice($byNews, 0, 60, true) as $kk => $v) { [$nn, $ni] = explode('|', $kk);
    echo '<tr><td class="l">' . $h($nn) . '</td><td>' . (int)$ni . '</td>';
    foreach ($R as $k) if ($k !== 'old') { $x = $v[$k] ?? [0, 0.0]; echo '<td>' . $x[0] . '</td><td class="' . ($x[1] > 0 ? 'g' : ($x[1] < 0 ? 'r' : '')) . '">' . $sg($x[1]) . '</td>'; }
    echo '</tr>'; }
echo '</table></div>';

// ---- 6. calm table: which news counts as "calm" under MIX-B
if (is_file($calmFile)) {
    $ct = json_decode((string)file_get_contents($calmFile), true); $xm = (float)($ct['xmax'] ?? 1.5);
    $tr = array_values(array_filter($ct['rows'] ?? [], fn($r) => $r['n'] >= ($ct['min'] ?? 8) && $r['imp'] >= 2));
    $g = [];
    foreach ($tr as $r) { $kk = $r['name'] . '|' . $r['imp']; if (!isset($g[$kk])) $g[$kk] = ['pairs' => 0, 'calm' => 0, 'x0' => 0.0, 'max' => 0.0];
        $g[$kk]['pairs']++; $g[$kk]['x0'] += $r['x0']; $g[$kk]['max'] = max($g[$kk]['max'], $r['x0']);
        if ($r['calm'] <= 1 && $r['x0'] <= $xm) $g[$kk]['calm']++; }
    uasort($g, fn($a, $b) => [$b['calm'] / $b['pairs'], $a['x0'] / $a['pairs']] <=> [$a['calm'] / $a['pairs'], $b['x0'] / $b['pairs']]);
    echo '<h3>6. 2&#9733; and 3&#9733; news: how often it counts as calm (MIX-B, all years)</h3><p class="muted">"Calm pairs" = pairs where this news is calm by the next candle AND its news candle is &le; ' . $h($xm) . '&times; normal. Those pairs only wait for the news candle under MIX-B; all others keep 5 / 8.</p>';
    echo '<div class="scroll"><table><tr><th class="l">news</th><th>stars</th><th>pairs measured</th><th>calm pairs</th><th>avg news candle &times; normal</th><th>biggest</th></tr>';
    foreach ($g as $kk => $x) { [$nn, $ni] = explode('|', $kk); $sh = $x['calm'] / $x['pairs'];
        echo '<tr><td class="l">' . $h($nn) . '</td><td>' . (int)$ni . '</td><td>' . $x['pairs'] . '</td><td class="' . ($sh >= 0.5 ? 'g' : ($sh == 0 ? 'r' : '')) . '">' . $x['calm'] . '</td><td>' . number_format($x['x0'] / $x['pairs'], 2) . '</td><td>' . number_format($x['max'], 2) . '</td></tr>'; }
    echo '</table></div>';
}

// ---- 7. changed signals for the detail rule
$ch = array_values(array_filter($rows, fn($r) => $r[$only] !== $r['old']));
echo '<h3>7. Signals that changed under ' . $h(NM_RULES[$only]) . ' (' . count($ch) . ', first 400)</h3><p class="muted">Check a few on the candle chart (test.php) to make sure the rule behaves as intended. News column: name, stars, calm-after candles, news candle &times; normal (from earlier releases).</p>';
$names = ['D' => 'Direct win', 'M' => 'MTG1 win', 'L' => 'Loss', 'N' => 'Not formed'];
echo '<div class="scroll"><table><tr><th class="l">pair</th><th class="l">signal (IST)</th><th class="l">dir</th><th class="l">case</th><th class="l">OLD</th><th class="l">' . strtoupper($only) . '</th><th>profit change</th><th class="l">news near the signal</th></tr>';
foreach (array_slice($ch, 0, 400) as $r) { $dv = $pnl($r[$only]) - $pnl($r['old']);
    $nl = implode('<br>', array_map(function ($it) use ($h) { $p = array_pad(explode('~', $it), 4, ''); return $h($p[0]) . ' (' . $p[1] . '&#9733;, calm ' . ($p[2] === '' ? '?' : $p[2]) . ', ' . ($p[3] === '' ? '?' : $p[3] . '&times;') . ')'; }, array_filter(explode(';', $r['news']))));
    echo '<tr><td class="l">' . $h($r['pair']) . '</td><td class="l">' . $h($r['sig']) . '</td><td class="l">' . $h($r['dir']) . '</td><td class="l">' . $h($r['case']) . '</td><td class="l">' . $names[$r['old']] . '</td><td class="l">' . $names[$r[$only]] . '</td><td class="' . ($dv > 0 ? 'g' : ($dv < 0 ? 'r' : '')) . '">' . $sg($dv) . '</td><td class="l" style="font-size:12.5px">' . $nl . '</td></tr>'; }
echo '</table></div></body></html>';

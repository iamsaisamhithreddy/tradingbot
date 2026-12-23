<?php
// =============================================================================
// UPGRADE V2 - NEWS CALM LAB              (READ-ONLY: writes nothing to the database)
//
// Question: instead of the FIXED news wait (1 star = news candle only, 2 stars = 5 candles, 3 stars = 8 candles),
// wait exactly as long as THIS news usually takes to calm down on THIS pair - and does that change the results?
//
// "Calm after N" is measured exactly like the News impact page (windows-app/news_impact.php):
//   normal  = average high-low of the 12 candles before the release
//   profile = size of the release candle and the 10 candles after it, in x normal
//   calm    = first candle after the release whose AVERAGE size (over all earlier releases of that news on that pair)
//             is <= 1.3x normal  ->  cooldown = that many candles (news candle included)
//   calm on candle 1 -> treated like the 1-star rule (just wait for the news candle). Not calm within 10 -> 10.
//
// WALK-FORWARD (no peeking): a trade on day D only uses releases measured BEFORE day D. A news/pair with fewer than
// &min=8 earlier releases falls back to the old fixed rule. Every other strategy rule is unchanged (same core.php).
//
//   upgrade_v2/news_calm_lab.php?view=scan&budget=30&reset=1     1. scan (keep the tab open, continues by itself)
//   upgrade_v2/news_calm_lab.php                                2. results
// =============================================================================
ini_set('display_errors', 1);
error_reporting(E_ALL);
ini_set('memory_limit', '768M');

$cfg = require __DIR__ . '/config.php';
require_once __DIR__ . '/source.php';
require_once __DIR__ . '/engine.php';

$isCli = php_sapi_name() === 'cli';
$args  = $isCli ? (function () { parse_str(implode('&', array_slice($GLOBALS['argv'], 1)), $a); return $a; })() : $_GET;
$view  = ($args['view'] ?? '') === 'scan' ? 'scan' : 'sum';
$h     = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };

const NC_K      = 10;      // candles measured after the release (same as the News impact page)
const NC_BEFORE = 12;      // candles before the release = "normal"
const NC_CALM   = 1.3;     // calm = back to <= 1.3x normal
$csvFile   = __DIR__ . '/news_calm_events.csv';
$stateFile = __DIR__ . '/news_calm_state.json';
$calmFile  = __DIR__ . '/news_calm_table.json';
$cols = ['pair', 'sig', 'dir', 'old', 'new', 'news_measured', 'news_fixed'];

// D = Direct win, M = MTG1 win, L = loss, N = setup not formed, P = pending
function nc_class(array $ev): string
{
    if ($ev['result'] === 'win') return $ev['reason'] === 'Direct Win' ? 'D' : 'M';
    if ($ev['result'] === 'loss') return 'L';
    return $ev['result'] === 'pending' ? 'P' : 'N';
}

// measured cooldown for news $key, or null when there is not enough history (-> old fixed rule)
function nc_calm_len(array $acc, string $key, int $minRel): ?int
{
    if (!isset($acc[$key]) || $acc[$key]['n'] < $minRel) return null;
    $a = $acc[$key];
    for ($k = 1; $k <= NC_K; $k++) {
        if (($a['c'][$k] ?? 0) > 0 && $a['s'][$k] / $a['c'][$k] <= NC_CALM) return $k;
    }
    return NC_K;
}

// size profile of one release (release candle + K after, in x normal) or null when the candles are not there
function nc_profile(array $candles, array $idx, int $ts): ?array
{
    $t0 = $ts - ($ts % 300);
    $after = [];
    for ($k = 0; $k <= NC_K; $k++) { $j = $idx[$t0 + $k * 300] ?? null; if ($j === null) break; $after[] = $candles[$j]; }
    if (count($after) < 7) return null;
    $sum = 0.0; $nb = 0;
    for ($k = 1; $k <= NC_BEFORE; $k++) { $j = $idx[$t0 - $k * 300] ?? null; if ($j === null) continue; $sum += $candles[$j]['high'] - $candles[$j]['low']; $nb++; }
    if ($nb < 6) return null;
    $normal = $sum / $nb; if ($normal <= 0) return null;
    $p = [];
    foreach ($after as $k => $c) $p[$k] = ($c['high'] - $c['low']) / $normal;
    return $p;
}

function nc_fetch_many(array $cfg, array $batch): array
{
    $out = array_fill(0, count($batch), false);
    if (!is_dir($cfg['temp_dir'])) @mkdir($cfg['temp_dir'], 0755, true);
    $mh = curl_multi_init(); $hs = [];
    foreach ($batch as $k => [$pair, $date]) {
        if (is_local_day($date)) { $out[$k] = acquire_day_file($cfg, $pair, $date); continue; }
        $name = "FX_{$pair}-{$date}.csv"; $year = substr($date, 0, 4);
        $url = "https://raw.githubusercontent.com/{$cfg['github_owner']}/{$cfg['repo_prefix']}{$year}/{$cfg['branch']}/{$pair}/{$name}";
        $tmp = $cfg['temp_dir'] . '/nc_' . $name . '.' . getmypid() . '.' . $k; $fh = fopen($tmp, 'wb'); if (!$fh) continue;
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
        else @unlink($tmp);                              // stays false -> acquire_day_file retries / tries other repos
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
    $minRel = max(1, min(100, (int)($args['min'] ?? 8)));
    $reset  = ($args['reset'] ?? '0') === '1';
    $IST    = new DateTimeZone('Asia/Kolkata');

    // every pair-day that produced a stored signal (any result), oldest first -> the walk-forward order
    $list = [];
    $q = "SELECT p.pair_name, DATE(p.signal_generation_ist) AS d FROM prediction_trade_data p
          WHERE p.signal_generation_ist IS NOT NULL GROUP BY p.pair_name, DATE(p.signal_generation_ist) ORDER BY d, p.pair_name";
    if ($res = $conn->query($q)) { while ($x = $res->fetch_row()) $list[] = [strtoupper(str_replace(['/', '_', ' '], '', $x[0])), $x[1]]; $res->free(); }
    else die("Cannot read prediction_trade_data: {$conn->error}\n");
    $total = count($list);
    if ($total === 0) die("No stored signals.\n");
    $key = md5(implode(',', $cols) . "|{$minRel}|{$total}|" . $list[0][1] . '|' . $list[$total - 1][1]);

    $state = ['key' => $key, 'i' => 0, 'rows' => 0, 'files' => 0, 'missing' => 0, 'acc' => []];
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
            if ($dt->format('H:i:s') === '00:00:00') continue;              // tentative / all-day rows, as on the News impact page
            $out[] = ['name' => trim((string)$name), 'impact' => (int)$impact, 'time' => $dt->getTimestamp()];
        }
        $st->close(); return $out;
    };

    echo "NEWS CALM SCAN: {$total} pair-days with stored signals (min {$minRel} earlier releases per news/pair)\n";
    $t0 = time(); $out = fopen($csvFile, 'a'); $stopErr = false; $newsDate = null; $news = [];
    for ($i = $state['i']; $i < $total; ) {
        if (time() - $t0 >= $budget) break;
        $batch = array_slice($list, $i, $par); $bn = count($batch);
        $files = nc_fetch_many($cfg, $batch);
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

            // the same news list twice: old fixed rule, and with the measured cooldown (only from EARLIER days)
            $newsNew = []; $nm = 0; $nf = 0;
            foreach ($news as $nw) {
                $len = nc_calm_len($acc, $nw['name'] . '|' . $pair, $minRel);
                if ($len === null) { $len = $nw['impact'] >= 3 ? 8 : ($nw['impact'] === 2 ? 5 : 1); $nf++; } else $nm++;
                $newsNew[] = ['impact' => $nw['impact'], 'time' => $nw['time'], 'cd' => $len];
            }
            $newsOld = array_map(fn($nw) => ['impact' => $nw['impact'], 'time' => $nw['time']], $news);

            $rOld = scan_day($cfg, $pair, $date, $candles, $newsOld, true);
            $rNew = scan_day($cfg, $pair, $date, $candles, $newsNew, true);
            $newBy = []; foreach ($rNew['signals'] as $sg) $newBy[$sg['alert_time']] = $sg;
            foreach ($rOld['signals'] as $sg) {
                $sn = $newBy[$sg['alert_time']] ?? null; if (!$sn) continue;
                fputcsv($out, [$pair, (new DateTime('@' . $sg['alert_time']))->setTimezone($IST)->format('Y-m-d H:i:s'), $sg['direction'],
                               nc_class($sg['eval']), nc_class($sn['eval']), $nm, $nf]);
                $state['rows']++;
            }

            // now learn from this day's releases (used from the next day on)
            $idx = []; foreach ($candles as $k => $c) $idx[$c['time']] = $k;
            $seen = [];
            foreach ($news as $nw) {
                $k2 = $nw['name'] . '|' . $pair; $t5 = $nw['time'] - ($nw['time'] % 300);
                if (isset($seen[$k2][$t5])) continue; $seen[$k2][$t5] = true;
                $p = nc_profile($candles, $idx, $nw['time']); if ($p === null) continue;
                if (!isset($acc[$k2])) $acc[$k2] = ['n' => 0, 'imp' => $nw['impact'], 's' => array_fill(0, NC_K + 1, 0.0), 'c' => array_fill(0, NC_K + 1, 0)];
                $acc[$k2]['n']++; $acc[$k2]['imp'] = max($acc[$k2]['imp'], $nw['impact']);
                foreach ($p as $k => $x) { $acc[$k2]['s'][$k] += $x; $acc[$k2]['c'][$k]++; }
            }
        }
        $state['acc'] = $acc;
        file_put_contents($stateFile, json_encode($state));
    }
    fclose($out); $state['acc'] = $acc; file_put_contents($stateFile, json_encode($state));
    $done = $state['i'] >= $total;
    if ($done) {                                         // final calm table (all years) for the results page
        $tab = [];
        foreach ($acc as $k2 => $a) {
            [$nm2, $pr] = explode('|', $k2, 2);
            $prof = []; for ($k = 0; $k <= NC_K; $k++) $prof[$k] = $a['c'][$k] ? round($a['s'][$k] / $a['c'][$k], 2) : null;
            $tab[] = ['name' => $nm2, 'pair' => $pr, 'imp' => $a['imp'], 'n' => $a['n'], 'calm' => nc_calm_len($acc, $k2, 1), 'x0' => $prof[0]];
        }
        file_put_contents($calmFile, json_encode(['min' => $minRel, 'rows' => $tab]));
    }
    printf("PROGRESS %.1f%% (%d of %d) | signals written %d | files %d, missing %d | news/pair measured so far %d\n",
        100 * $state['i'] / $total, $state['i'], $total, $state['rows'], $state['files'], $state['missing'], count($acc));
    echo $done ? "DONE - open news_calm_lab.php for the results.\n" : ($stopErr ? "STOPPED on an error (reload to retry)\n" : "PAUSED (continues automatically)\n");
    if (!$isCli && !$done && !$stopErr) { $q2 = $_GET; unset($q2['reset']); header('Refresh: 2; url=' . strtok($_SERVER['REQUEST_URI'], '?') . '?' . http_build_query($q2)); }
    exit;
endif;

// =============================================================================
// 2. RESULTS
// =============================================================================
$payout = max(0.1, min(2.0, (float)($args['payout'] ?? 0.85)));
$split  = (isset($args['split']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $args['split'])) ? $args['split'] : '2021-07-01';
$mult   = (1 + $payout) / $payout;                     // MTG1 stake so an MTG1 win nets +payout
$fmt    = fn($v) => $v === null ? '-' : number_format(100 * $v, 1) . '%';

echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>News Calm Test</title><style>
 body{font-family:Arial,Helvetica,sans-serif;margin:16px;max-width:1050px;color:#222;font-size:15px}
 table{border-collapse:collapse;font-size:14px;margin:6px 0} th,td{border:1px solid #ddd;padding:4px 9px;text-align:right} th{background:#f3f3f3} td.l,th.l{text-align:left}
 .g{background:#e3f6e3} .r{background:#fbe5e5} .muted{color:#666;font-size:13px} form{background:#f4f6f8;border:1px solid #dde;padding:10px;border-radius:8px}
 .verdict{border-radius:10px;padding:14px;margin:14px 0;font-size:17px} .no{background:#fdecea;border:2px solid #e57373} .yes{background:#e8f5e9;border:2px solid #66bb6a} .meh{background:#fff8e1;border:2px solid #ffb300}
</style></head><body><h2>News wait: fixed candles vs. measured "calm again" per news and pair</h2>
<p class="muted">Read-only. Old rule: 1&#9733; = wait for the news candle, 2&#9733; = 5 candles, 3&#9733; = 8 candles. New rule: wait until that news is usually back to &le; 1.3&times; normal candle size on that pair (walk-forward: only releases from earlier days are used). Every other rule is identical.</p>';
if (!is_file($csvFile)) { echo '<p>No data yet. Run <a href="?view=scan&amp;budget=30&amp;reset=1">news_calm_lab.php?view=scan&amp;budget=30&amp;reset=1</a> first (keep the tab open, it continues by itself).</p></body></html>'; exit; }
if (is_file($stateFile)) { $st = json_decode((string)file_get_contents($stateFile), true); if (!is_file($calmFile) || filemtime($calmFile) < filemtime($csvFile) - 5) echo '<p class="r" style="padding:8px">Scan not finished yet (' . (int)($st['i'] ?? 0) . ' pair-days done) - numbers below are partial. <a href="?view=scan&amp;budget=30">Continue the scan</a>.</p>'; }

echo '<form method="get">Payout <input name="payout" value="' . $h($payout) . '" size="4"> &nbsp; Old / new years split <input name="split" value="' . $h($split) . '" size="10"> <button>Update</button></form>';

$cls = ['D', 'M', 'L', 'N', 'P'];
$names = ['D' => 'Direct win', 'M' => 'MTG1 win', 'L' => 'Loss', 'N' => 'Not formed', 'P' => 'Pending'];
$T = []; $X = []; $byPer = [];
foreach (['old', 'new'] as $r) { $T[$r] = array_fill_keys($cls, 0); foreach ([0, 1] as $p) $byPer[$r][$p] = array_fill_keys($cls, 0); }
foreach ($cls as $a) foreach ($cls as $b) $X[$a][$b] = 0;
$changed = []; $n = 0; $nm = 0; $nf = 0;
$fh = fopen($csvFile, 'r'); $hdr = fgetcsv($fh, 0, ',', '"', ''); $ix = array_flip($hdr);
while (($d = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    if (count($d) !== count($hdr)) continue;
    $o = $d[$ix['old']]; $w = $d[$ix['new']]; $per = $d[$ix['sig']] < $split ? 0 : 1; $n++;
    $T['old'][$o]++; $T['new'][$w]++; $byPer['old'][$per][$o]++; $byPer['new'][$per][$w]++; $X[$o][$w]++;
    if ($o !== $w && count($changed) < 400) $changed[] = $d;
}
fclose($fh);

$stats = function (array $c) use ($payout, $mult) {
    $tr = $c['D'] + $c['M'] + $c['L'];
    $pnl = ($c['D'] + $c['M']) * $payout - $c['L'] * (1 + $mult);
    return ['tr' => $tr, 'wr' => $tr ? ($c['D'] + $c['M']) / $tr : null, 'dr' => $tr ? $c['D'] / $tr : null, 'mr' => $tr ? $c['M'] / $tr : null,
            'lr' => $tr ? $c['L'] / $tr : null, 'pnl' => $pnl, 'ev' => $tr ? $pnl / $tr : null];
};
$so = $stats($T['old']); $sn = $stats($T['new']);

echo '<h3>1. Totals on the same ' . number_format($n) . ' signals</h3><table><tr><th class="l">rule</th><th>trades taken</th><th>Direct</th><th>MTG1</th><th>Loss</th><th>not formed</th><th>win % (with MTG1)</th><th>Direct %</th><th>MTG1 %</th><th>loss %</th><th>profit (base stake 1)</th><th>EV / trade</th></tr>';
foreach (['old' => 'OLD fixed wait', 'new' => 'NEW measured calm'] as $r => $lab) {
    $s = $r === 'old' ? $so : $sn; $c = $T[$r];
    echo '<tr><td class="l"><b>' . $lab . '</b></td><td>' . $s['tr'] . '</td><td>' . $c['D'] . '</td><td>' . $c['M'] . '</td><td>' . $c['L'] . '</td><td>' . $c['N'] . '</td><td><b>' . $fmt($s['wr']) . '</b></td><td>' . $fmt($s['dr']) . '</td><td>' . $fmt($s['mr']) . '</td><td>' . $fmt($s['lr']) . '</td>'
       . '<td class="' . ($s['pnl'] >= 0 ? 'g' : 'r') . '">' . sprintf('%+.1f', $s['pnl']) . '</td><td>' . ($s['ev'] === null ? '-' : sprintf('%+.3f', $s['ev'])) . '</td></tr>';
}
echo '</table><p class="muted">MTG1 stake = ' . number_format($mult, 2) . '&times; base, so a Direct or MTG1 win nets +' . $h($payout) . ' and a loss costs ' . number_format(1 + $mult, 2) . '. Pending rows (day not complete) are left out.</p>';

echo '<h3>2. Old years vs new years (split ' . $h($split) . ')</h3><table><tr><th class="l">period</th><th class="l">rule</th><th>trades</th><th>win %</th><th>Direct %</th><th>loss %</th><th>EV / trade</th></tr>';
$perOk = [true, true];
foreach ([0 => 'before ' . $split, 1 => 'from ' . $split] as $p => $lab) {
    $a = $stats($byPer['old'][$p]); $b = $stats($byPer['new'][$p]);
    $perOk[$p] = $a['ev'] !== null && $b['ev'] !== null && $b['ev'] > $a['ev'];
    foreach (['OLD' => $a, 'NEW' => $b] as $rn => $s)
        echo '<tr' . ($rn === 'NEW' ? ' class="' . ($perOk[$p] ? 'g' : 'r') . '"' : '') . '><td class="l">' . $lab . '</td><td class="l">' . $rn . '</td><td>' . $s['tr'] . '</td><td>' . $fmt($s['wr']) . '</td><td>' . $fmt($s['dr']) . '</td><td>' . $fmt($s['lr']) . '</td><td>' . ($s['ev'] === null ? '-' : sprintf('%+.3f', $s['ev'])) . '</td></tr>';
}
echo '</table>';

echo '<h3>3. What happened to each signal (rows = old result, columns = new result)</h3><table><tr><th class="l">old \\ new</th>';
foreach ($cls as $b) echo '<th>' . $names[$b] . '</th>';
echo '<th>total</th></tr>';
foreach ($cls as $a) {
    $rt = array_sum($X[$a]); if (!$rt) continue;
    echo '<tr><td class="l"><b>' . $names[$a] . '</b></td>';
    foreach ($cls as $b) { $v = $X[$a][$b]; $good = ($a === 'L' && in_array($b, ['D', 'M', 'N'], true)) || ($a === 'M' && $b === 'D') || ($a === 'N' && in_array($b, ['D', 'M'], true));
        $bad = ($b === 'L' && $a !== 'L') || ($a === 'D' && in_array($b, ['M', 'N'], true)) || ($a === 'M' && $b === 'N');
        echo '<td class="' . ($a === $b || !$v ? '' : ($good ? 'g' : ($bad ? 'r' : ''))) . '">' . ($a === $b ? '<span class="muted">' . $v . '</span>' : $v) . '</td>'; }
    echo '<td>' . $rt . '</td></tr>';
}
echo '</table><p class="muted">Diagonal (grey) = unchanged. Green = better for you (loss avoided or turned into a win, MTG1 became Direct, new win). Red = worse.</p>';

$dEv = ($sn['ev'] ?? 0) - ($so['ev'] ?? 0); $cv = ($perOk[0] && $perOk[1]) ? 'yes' : ($dEv > 0 ? 'meh' : 'no');
echo '<div class="verdict ' . $cv . '">' . ($cv === 'yes'
    ? '<b>The measured calm wait is better in old AND new years</b> (EV per trade ' . sprintf('%+.3f', $so['ev']) . ' &rarr; ' . sprintf('%+.3f', $sn['ev']) . ').'
    : ($cv === 'meh' ? '<b>Slightly better overall, but not in both periods</b> - could be luck. EV ' . sprintf('%+.3f', (float)$so['ev']) . ' &rarr; ' . sprintf('%+.3f', (float)$sn['ev']) . '.'
    : '<b>The measured calm wait does not beat the fixed wait</b> (EV ' . sprintf('%+.3f', (float)$so['ev']) . ' &rarr; ' . sprintf('%+.3f', (float)$sn['ev']) . ').'))
    . '<br><span style="font-size:14px">Only signals with news inside their streak window can change; ' . number_format(array_sum(array_map(fn($a) => array_sum($X[$a]) - $X[$a][$a], $cls))) . ' of ' . number_format($n) . ' changed.</span></div>';

// ---- the calm table itself
if (is_file($calmFile)) {
    $ct = json_decode((string)file_get_contents($calmFile), true); $rows = $ct['rows'] ?? [];
    $rows = array_values(array_filter($rows, fn($r) => $r['n'] >= ($ct['min'] ?? 8) && $r['imp'] > 0));
    $q = strtoupper(trim((string)($args['q'] ?? '')));
    if ($q !== '') $rows = array_values(array_filter($rows, fn($r) => strpos(strtoupper($r['name'] . ' ' . $r['pair']), $q) !== false));
    usort($rows, fn($a, $b) => [$b['imp'], $b['n']] <=> [$a['imp'], $a['n']]);
    $dist = []; foreach ($rows as $r) { $old = $r['imp'] >= 3 ? 8 : ($r['imp'] === 2 ? 5 : 1); $dist[$r['imp']][$r['calm'] <=> $old] = ($dist[$r['imp']][$r['calm'] <=> $old] ?? 0) + 1; }
    echo '<h3>4. Measured calm per news and pair (all years, at least ' . (int)($ct['min'] ?? 8) . ' releases)</h3>';
    echo '<table><tr><th class="l">stars</th><th>old fixed wait</th><th>measured shorter</th><th>same</th><th>measured longer</th></tr>';
    foreach ([3, 2, 1] as $im) if (isset($dist[$im])) echo '<tr><td class="l">' . str_repeat('&#9733;', $im) . '</td><td>' . ($im >= 3 ? 8 : ($im === 2 ? 5 : 1)) . '</td><td>' . ($dist[$im][-1] ?? 0) . '</td><td>' . ($dist[$im][0] ?? 0) . '</td><td>' . ($dist[$im][1] ?? 0) . '</td></tr>';
    echo '</table>';
    echo '<form method="get"><input type="hidden" name="payout" value="' . $h($payout) . '"><input type="hidden" name="split" value="' . $h($split) . '">Filter news / pair <input name="q" value="' . $h($q) . '" placeholder="e.g. unemployment audusd"> <button>Filter</button></form>';
    echo '<table><tr><th class="l">news</th><th class="l">pair</th><th>stars</th><th>releases</th><th>news candle &times; normal</th><th>calm after (candles)</th><th>old wait</th></tr>';
    foreach (array_slice($rows, 0, 300) as $r) { $old = $r['imp'] >= 3 ? 8 : ($r['imp'] === 2 ? 5 : 1);
        echo '<tr><td class="l">' . $h($r['name']) . '</td><td class="l">' . $h($r['pair']) . '</td><td>' . (int)$r['imp'] . '</td><td>' . (int)$r['n'] . '</td><td>' . $h($r['x0']) . '</td>'
           . '<td class="' . ($r['calm'] < $old ? 'g' : ($r['calm'] > $old ? 'r' : '')) . '"><b>' . (int)$r['calm'] . '</b></td><td>' . $old . '</td></tr>'; }
    echo '</table><p class="muted">Green = the news calms down faster than the fixed rule waits; red = it needs longer. First 300 rows shown.</p>';
}

// ---- changed signals list
if ($changed) {
    echo '<h3>5. Signals whose result changed (first ' . count($changed) . ')</h3><table><tr><th class="l">pair</th><th class="l">signal (IST)</th><th class="l">dir</th><th class="l">old</th><th class="l">new</th></tr>';
    foreach ($changed as $d) echo '<tr><td class="l">' . $h($d[0]) . '</td><td class="l">' . $h($d[1]) . '</td><td class="l">' . $h($d[2]) . '</td><td class="l">' . $names[$d[3]] . '</td><td class="l">' . $names[$d[4]] . '</td></tr>';
    echo '</table>';
}
echo '</body></html>';

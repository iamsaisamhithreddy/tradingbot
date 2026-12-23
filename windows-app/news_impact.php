<?php
/**
 * news_impact.php: how each news item moves your pairs (and your FFLC results near it)
 *
 *   ?key=APP_KEY&action=list[&q=cpi]                         news names with release counts
 *   ?key=APP_KEY&action=impact&name=USD CPI m/m&pair=EURUSD[&years=2][&similar=1]
 *
 * Uses economic_events (event_name, impact, event_time) + 5-minute candle CSVs.
 * Candle source priority (handled by history.php):
 *   1. Live server folder  dataset/dataset/{PAIR}/FX_{PAIR}-{day}.csv
 *   2. Local cache         notify_data/hist/{PAIR}/FX_{PAIR}-{day}.csv
 *   3. GitHub repos        Historical-Dataset-{YEAR}/{PAIR}/FX_{PAIR}-{day}.csv (2016 →); current week from the hosting
 * Rows at exactly 00:00 are skipped (tentative / all-day items, not real release times).
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require __DIR__ . '/config.php';
tdfy_check_app_key();
date_default_timezone_set('Asia/Kolkata');
@set_time_limit(300);                 // nothing is cached on the hosting any more: every request downloads from GitHub

// ── Load the GitHub-backed history library ────────────────────────────────────
require_once __DIR__ . '/history.php';
// hist_day($pair, $day) now available; returns candles keyed by unix timestamp,
// current week from the hosting, every other day downloaded from GitHub (not kept).
// ─────────────────────────────────────────────────────────────────────────────

function out(array $d): void { echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

try { $db = tdfy_db(); } catch (Throwable $e) { out(['ok' => false, 'error' => 'Database: ' . $e->getMessage()]); }
$tz  = new DateTimeZone(EVENTS_TIMEZONE);
$ist = new DateTimeZone('Asia/Kolkata');
$action = $_GET['action'] ?? 'list';

/* ------------------------------ list ------------------------------ */
if ($action === 'list') {
    $q = trim((string)($_GET['q'] ?? ''));
    $sql = "SELECT event_name, COUNT(*) AS n, MAX(event_time) AS last_time, GROUP_CONCAT(DISTINCT impact) AS impacts
            FROM economic_events WHERE TIME(event_time) <> '00:00:00'" . ($q !== '' ? " AND event_name LIKE ?" : '') . "
            GROUP BY event_name HAVING n > 1 ORDER BY n DESC LIMIT 400";
    $st = $db->prepare($sql);
    $st->execute($q !== '' ? ['%' . $q . '%'] : []);
    $rows = array_map(fn($r) => ['name' => $r['event_name'], 'n' => (int)$r['n'], 'last' => $r['last_time'],
        'impact' => max(array_map(fn($x) => in_array(strtolower(trim($x)), ['3', 'high'], true) ? 3 : (in_array(strtolower(trim($x)), ['2', 'medium'], true) ? 2 : 1), explode(',', (string)$r['impacts'])))],
        $st->fetchAll(PDO::FETCH_ASSOC));
    out(['ok' => true, 'news' => $rows]);
}

/* ------------------------------ impact ------------------------------ */
$name   = trim((string)($_GET['name'] ?? ''));
$pair   = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)($_GET['pair'] ?? 'EURUSD')));
$years  = max(0, min(10, (int)($_GET['years'] ?? 0)));   // 0 = all
$similar = !empty($_GET['similar']);
if ($name === '' || !preg_match('/^[A-Z]{6}$/', $pair)) out(['ok' => false, 'error' => 'Pick a news item and a pair']);

$pip = strpos($pair, 'JPY') !== false ? 0.01 : 0.0001;

/**
 * Candle for a specific unix timestamp, using history.php so we get
 * GitHub data (2016 →) for every day outside the current week.
 */
function candle_at_hist(string $pair, int $t): ?array {
    $day = date('Y-m-d', $t);
    $c   = hist_day($pair, $day);   // from history.php – live folder → cache → GitHub
    return $c[$t] ?? null;
}

function session_of(int $ts): string {
    $hm = date('H:i', $ts);
    if ($hm >= '12:30' && $hm < '17:30') return 'London';
    if ($hm >= '17:30' && $hm < '21:30') return 'London + NY';
    if ($hm >= '21:30' || $hm < '03:30') return 'New York (late)';
    return 'Asia';
}

$where = $similar ? 'event_name LIKE ?' : 'event_name = ?';
$args  = [$similar ? '%' . $name . '%' : $name];
if ($years) { $where .= ' AND event_time >= ?'; $args[] = date('Y-m-d', strtotime("-$years years")); }
$st = $db->prepare("SELECT event_name, impact, event_time FROM economic_events WHERE $where AND TIME(event_time) <> '00:00:00' ORDER BY event_time");
$st->execute($args);
$events = $st->fetchAll(PDO::FETCH_ASSOC);

// ── Pre-fetch all needed calendar days in parallel (8 at a time) ─────────────
// This converts what would be hundreds of sequential GitHub requests into a
// small number of parallel batches that complete before the loop starts.
$wanted = [];
foreach ($events as $e) {
    $ts = (new DateTime((string)$e['event_time'], $tz))->getTimestamp();
    $t0 = $ts - ($ts % 300);
    // candles we'll need: 12 before + 11 after the release (candles 0..10)
    for ($k = -12; $k <= 10; $k++) {
        $day = date('Y-m-d', $t0 + $k * 300);
        $wanted[] = [$pair, $day];
    }
}
// hist_prefetch deduplicates, skips already-local and known-missing days
hist_prefetch($wanted);
// ─────────────────────────────────────────────────────────────────────────────

$K   = 10;   // candles measured after the release (50 min)
$rel = [];
$seen = [];
foreach ($events as $e) {
    $ts = (new DateTime((string)$e['event_time'], $tz))->getTimestamp();
    $t0 = $ts - ($ts % 300);                             // candle that contains the release
    if (isset($seen[$t0])) continue;                     // same minute listed twice
    $seen[$t0] = true;

    // the release candle + K candles after, plus 12 candles before as "normal"
    $after = [];
    for ($k = 0; $k <= $K; $k++) {
        $c = candle_at_hist($pair, $t0 + $k * 300);
        if (!$c) break;
        $after[] = $c;
    }
    if (count($after) < 7) continue;   // not enough candle data for this release

    $before = [];
    for ($k = 1; $k <= 12; $k++) {
        $c = candle_at_hist($pair, $t0 - $k * 300);
        if ($c) $before[] = $c;
    }
    if (count($before) < 6) continue;

    $normal = array_sum(array_map(fn($c) => $c['h'] - $c['l'], $before)) / count($before);
    if ($normal <= 0) continue;

    $first     = $after[0];
    $firstDir  = $first['c'] > $first['o'] ? 1 : ($first['c'] < $first['o'] ? -1 : 0);
    $firstMove = $first['c'] - $first['o'];
    $range     = fn(int $n) => max(array_column(array_slice($after, 0, $n), 'h')) - min(array_column(array_slice($after, 0, $n), 'l'));

    // reversal: next 3 candles take back at least half of the first candle's move
    $c3       = $after[min(3, count($after) - 1)]['c'];
    $reversed = $firstDir !== 0 && (
        ($firstDir > 0 && $c3 <= $first['c'] - 0.5 * abs($firstMove)) ||
        ($firstDir < 0 && $c3 >= $first['c'] + 0.5 * abs($firstMove))
    );
    $profile = array_map(fn($c) => round(($c['h'] - $c['l']) / $normal, 2), $after);

    $rel[] = [
        'ts'              => $ts,
        'date'            => date('Y-m-d', $ts),
        'time'            => date('H:i', $ts),
        'weekday'         => date('D', $ts),
        'session'         => session_of($ts),
        'impact'          => (string)$e['impact'],
        'name'            => (string)$e['event_name'],
        'first_dir'       => $firstDir,
        'first_pips'      => round(abs($firstMove) / $pip, 1),
        'first_range_pips'=> round(($first['h'] - $first['l']) / $pip, 1),
        'range15_pips'    => round($range(3) / $pip, 1),
        'range30_pips'    => round($range(6) / $pip, 1),
        'normal_pips'     => round($normal / $pip, 1),
        'x_normal'        => round(($first['h'] - $first['l']) / $normal, 2),
        'reversed'        => $reversed,
        'profile'         => $profile,
    ];
}

/* ------------------------------ summaries ------------------------------ */
function summarise(array $list): array {
    $n = count($list);
    if (!$n) return ['n' => 0];
    $avg  = fn($k) => round(array_sum(array_column($list, $k)) / $n, 1);
    $dirN = count(array_filter($list, fn($r) => $r['first_dir'] !== 0));
    return [
        'n'            => $n,
        'first_range'  => $avg('first_range_pips'),
        'range15'      => $avg('range15_pips'),
        'range30'      => $avg('range30_pips'),
        'normal'       => $avg('normal_pips'),
        'x_normal'     => round(array_sum(array_column($list, 'x_normal')) / $n, 2),
        'reversal_rate'=> $dirN ? round(count(array_filter($list, fn($r) => $r['reversed'])) / $dirN, 3) : null,
    ];
}

$sessions = [];
foreach (['Asia', 'London', 'London + NY', 'New York (late)'] as $s) {
    $sessions[$s] = summarise(array_values(array_filter($rel, fn($r) => $r['session'] === $s)));
}
$byYear = [];
foreach ($rel as $r) $byYear[substr($r['date'], 0, 4)][] = $r;
ksort($byYear);
$byYear = array_map('summarise', $byYear);

// average "candle size vs normal" for candle 0..K, and when it calms down (≤ 1.3× normal)
$profile = [];
for ($k = 0; $k <= $K; $k++) {
    $v = array_values(array_filter(array_map(fn($r) => $r['profile'][$k] ?? null, $rel), fn($x) => $x !== null));
    $profile[] = $v ? round(array_sum($v) / count($v), 2) : null;
}
$calmAfter = null;
foreach ($profile as $k => $x) {
    if ($k > 0 && $x !== null && $x <= 1.3) { $calmAfter = $k; break; }
}

/* ------------------------------ FFLC trades near this news ------------------------------ */
$fflc   = null;
$root   = dirname(__DIR__);
$engine = null;
foreach (array_merge([$root . '/price_track_send_alerts.php'], glob($root . '/*/price_track_send_alerts.php') ?: []) as $f) {
    if (is_file($f)) { $engine = $f; break; }
}
if ($engine && $rel) {
    $cacheFile = DATA_DIR . '/fflc_trades_' . date('Y-m-d') . '.json';
    $trades = is_file($cacheFile) ? json_decode((string)file_get_contents($cacheFile), true) : null;
    if (!is_array($trades)) {
        if (!defined('FFLC_TEST')) define('FFLC_TEST', true);
        require_once $engine;
        // Re-use hist_live_dir() from history.php (already loaded above) to
        // find the dataset folder rather than duplicating the search here.
        // candles: current week from the hosting, everything older from GitHub (history.php), downloaded in parallel first
        $ni_candles = function (string $pair, string $day): array {
            $p = norm_pair($pair); $rows = [];
            foreach ([date('Y-m-d', strtotime("$day -1 day")), $day] as $d) foreach (hist_day($p, $d) as $t => $c) $rows[$t] = ['t' => $t] + $c;
            ksort($rows);
            return array_values($rows);
        };
        foreach (glob(DATA_DIR . '/fflc_trades_*.json') ?: [] as $old) if ($old !== $cacheFile) @unlink($old);   // keep only today's result file
        $st = $db->prepare("SELECT raw_trade_id, pair_name, price_target, trade_direction,
                                   signal_generation_ist AS setup_ist
                            FROM prediction_trade_data
                            WHERE signal_generation_ist >= ? ORDER BY signal_generation_ist");
        $st->execute([date('Y-m-d', strtotime('-120 days'))]);
        $trades = [];
        $cc     = [];
        $allRows = $st->fetchAll(PDO::FETCH_ASSOC);
        $need = [];
        foreach ($allRows as $r) {
            $sts = strtotime((string)$r['setup_ist']) ?: 0; if (!$sts) continue;
            $p = norm_pair((string)$r['pair_name']);
            $need[] = [$p, date('Y-m-d', $sts)]; $need[] = [$p, date('Y-m-d', $sts - 86400)];
        }
        hist_prefetch($need);
        foreach ($allRows as $r) {
            $dir = strtoupper(trim((string)$r['trade_direction']));
            $dir = in_array($dir, ['UP', 'BUY', 'CALL'], true)      ? 'UP'
                 : (in_array($dir, ['DOWN', 'SELL', 'PUT'], true)   ? 'DOWN' : '');
            $sts = strtotime((string)$r['setup_ist']) ?: 0;
            if ($dir === '' || !$sts || !in_trade_window($sts)) continue;
            $tr  = ['id' => (string)$r['raw_trade_id'], 'pair' => trim((string)$r['pair_name']),
                    'dir' => $dir, 'level' => (float)$r['price_target'], 'setup_ts' => $sts];
            $key = norm_pair($tr['pair']) . date('Y-m-d', $sts);
            if (!isset($cc[$key])) $cc[$key] = $ni_candles($tr['pair'], date('Y-m-d', $sts));
            $s = new_state(); $take = null; $res = null; $mtg = null;
            foreach ($cc[$key] as $c) {
                if ($c['t'] < $sts) continue;
                foreach (on_candle_closed($s, $tr, $c) as $ev) {
                    if ($ev['type'] === 'take') $take = $ev;
                    if (in_array($ev['type'], ['win', 'loss'], true)) $res = $ev['type'];
                    if (in_array($ev['type'], ['mtg_win', 'mtg_loss'], true)) $mtg = $ev['type'];
                }
                if ($res === 'win' || $mtg) break;
            }
            if (!$take || !$res) continue;
            $entry = $take['candle']['t'] + 300;
            if (!in_trade_window($entry)) continue;
            $trades[] = ['entry' => $entry, 'pair' => norm_pair($tr['pair']), 'res' => $res, 'mtg' => $mtg];
        }
        @file_put_contents($cacheFile, json_encode($trades));
        foreach (glob(DATA_DIR . '/fflc_trades_*.json') ?: [] as $old) {
            if ($old !== $cacheFile) @unlink($old);
        }
    }
    $cur      = strtoupper(substr($name, 0, 3));
    $near     = []; $all = [];
    $relTimes = array_column($rel, 'ts');
    foreach ($trades as $t) {
        if (preg_match('/^[A-Z]{3}$/', $cur) && strpos($t['pair'], $cur) === false) continue;
        $all[] = $t;
        foreach ($relTimes as $rt) {
            if ($t['entry'] >= $rt - 15 * 60 && $t['entry'] <= $rt + 45 * 60) { $near[] = $t; break; }
        }
    }
    $wr     = fn($l) => $l ? round(count(array_filter($l, fn($t) => $t['res'] === 'win')) / count($l), 3) : null;
    $nearIds = array_map('serialize', $near);
    $away   = array_values(array_filter($all, fn($t) => !in_array(serialize($t), $nearIds, true)));
    $fflc   = ['days' => 120, 'currency' => $cur, 'near_n' => count($near), 'near_wr' => $wr($near),
               'away_n' => count($away), 'away_wr' => $wr($away)];
}

usort($rel, fn($a, $b) => $b['ts'] <=> $a['ts']);
foreach ($rel as &$r) unset($r['profile']);
unset($r);
out([
    'ok'            => true,
    'name'          => $name,
    'pair'          => $pair,
    'similar'       => $similar,
    'years'         => $years,
    'events_found'  => count($events),
    'measured'      => count($rel),
    'pip'           => $pip,
    'summary'       => summarise($rel),
    'sessions'      => $sessions,
    'by_year'       => $byYear,
    'profile'       => $profile,
    'calm_after'    => $calmAfter,
    'fflc'          => $fflc,
    'releases'      => array_slice($rel, 0, 60),
]);
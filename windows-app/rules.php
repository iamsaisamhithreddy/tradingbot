<?php
/**
 * rules.php: rejected-signal tracker ("did each rule save money or cost wins?")
 * URL  : https://tradeedify.in/windows-app/rules.php?key=APP_KEY&days=7
 * Data : notify_data/fflc_days/board_YYYY-MM-DD.json (written every few seconds by the alert engine)
 *
 * For every setup the engine did NOT trade, it looks at what the trade would have done:
 *   - setup closed (level broken without a valid run)  -> the next candle, + MTG1
 *   - skipped: outside hours / data late / cooldown     -> the real entry candle, + MTG1
 * and, for trades that WERE taken, compares results with and without each warning
 * (small wick, immediate reversal, Monday).
 * Money is in stake units: win +payout, loss then MTG1 win +payout, MTG1 loss -(1 + MTG stake).
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require __DIR__ . '/config.php';
tdfy_check_app_key();
date_default_timezone_set('Asia/Kolkata');

$days = max(1, min(90, (int)($_GET['days'] ?? 7)));
$dir = DATA_DIR . '/fflc_days';

$setups = [];
$payout = 0.85;
$usedDays = [];
for ($i = 0; $i < $days; $i++) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $f = "$dir/board_$d.json";
    if (!is_file($f)) continue;
    $j = json_decode((string)file_get_contents($f), true);
    if (!is_array($j) || empty($j['setups'])) continue;
    $payout = (float)($j['payout'] ?? $payout);
    $usedDays[] = $d;
    foreach ($j['setups'] as $s) { $s['_date'] = $d; $setups[] = $s; }
}
$m = (1 + $payout) / $payout;

/** stake units for a first result + optional MTG1 result; null when unknown */
function units(?string $first, ?string $mtg, float $p, float $m): ?float {
    if ($first === 'win') return $p;
    if ($first !== 'loss') return null;
    if ($mtg === 'win') return -1 + $m * $p;
    if ($mtg === 'loss') return -1 - $m;
    return -1.0;                                  // MTG1 not known yet
}
function bucket(): array { return ['n' => 0, 'known' => 0, 'wins' => 0, 'first_wins' => 0, 'losses' => 0, 'units' => 0.0, 'examples' => []]; }
function add(array &$b, ?string $first, ?string $mtg, float $p, float $m, array $s): void {
    $b['n']++;
    $u = units($first, $mtg, $p, $m);
    if ($u === null) return;
    $b['known']++;
    $won = $first === 'win' || $mtg === 'win';
    $won ? $b['wins']++ : $b['losses']++;
    if ($first === 'win') $b['first_wins']++;
    $b['units'] += $u;
    if (count($b['examples']) < 8) $b['examples'][] = ['date' => $s['_date'], 'pair' => $s['pair'], 'dir' => $s['dir'],
        'time' => isset($s['trade_ts']) && $s['trade_ts'] ? date('H:i', (int)$s['trade_ts']) : (isset($s['dead_ts']) ? date('H:i', (int)$s['dead_ts'] + 300) : ''),
        'result' => $won ? ($first === 'win' ? 'win' : 'mtg win') : ($mtg === 'loss' ? 'mtg loss' : 'loss')];
}

/* ---------------- blocked by a rule (not traded) ---------------- */
$blocked = [
    'closed'   => ['title' => 'Level broken without a valid run', 'rule' => 'Candles 1-2 must not touch the level; a close past the level closes the setup'] + bucket(),
    'late'     => ['title' => 'Signal arrived late', 'rule' => 'No TAKE if the break candle closed more than 45 s ago'] + bucket(),
    'cooldown' => ['title' => 'Cooldown after a loss', 'rule' => 'No new TAKE for 15 min after a loss (30 min same pair)'] + bucket(),
    'hours'    => ['title' => 'Outside trading hours', 'rule' => 'Entry candle must be 12:30–21:30 IST'] + bucket(),
    'locked'   => ['title' => 'Daily loss limit', 'rule' => 'Stop after the daily loss limit'] + bucket(),
];
$taken = bucket();
$flags = [
    'small_wick' => ['title' => 'Small wick on the break candle', 'rule' => 'Your rule: wait 1 candle (inform only)', 'with' => bucket(), 'without' => bucket()],
    'immediate'  => ['title' => 'Immediate reversal (under 6 candles)', 'rule' => 'Slides 35/37: 6+ candles before the break (inform only)', 'with' => bucket(), 'without' => bucket()],
    'monday'     => ['title' => 'Monday', 'rule' => 'Tagged, never blocked', 'with' => bucket(), 'without' => bucket()],
];
$invalidOnly = 0;

foreach ($setups as $s) {
    $st = $s['status'] ?? '';
    if ($st === 'dead') {
        add($blocked['closed'], $s['hyp_result'] ?? null, $s['hyp_mtg'] ?? null, $payout, $m, $s);
    } elseif ($st === 'skipped') {
        $r = $s['skip_reason'] ?? 'hours';
        if (!isset($blocked[$r])) $r = 'hours';
        add($blocked[$r], $s['skipped_result'] ?? null, $s['skipped_mtg'] ?? null, $payout, $m, $s);
    } elseif (in_array($st, ['win', 'loss', 'mtg_win', 'mtg_loss', 'traded'], true)) {
        $first = $st === 'win' ? 'win' : (in_array($st, ['loss', 'mtg_win', 'mtg_loss'], true) ? 'loss' : null);
        $mtg = $st === 'mtg_win' ? 'win' : ($st === 'mtg_loss' ? 'loss' : null);
        add($taken, $first, $mtg, $payout, $m, $s);
        $ck = $s['checks'] ?? [];
        $f = ['small_wick' => !empty($ck['small_wick']), 'immediate' => !empty($ck['immediate']),
              'monday' => (int)date('N', strtotime($s['_date'])) === 1];
        foreach ($f as $k => $on) add($flags[$k][$on ? 'with' : 'without'], $first, $mtg, $payout, $m, $s);
    } elseif ($st === 'invalid') {
        $invalidOnly++;
    }
}

$round = function (array $b) { $b['units'] = round($b['units'], 2); $b['win_rate'] = $b['known'] ? round($b['wins'] / $b['known'], 3) : null;
    $b['first_rate'] = $b['known'] ? round($b['first_wins'] / $b['known'], 3) : null; return $b; };
foreach ($blocked as $k => $b) {
    $b = $round($b);
    $b['saved_units'] = round(-$b['units'], 2);       // positive = the rule saved you money
    $b['verdict'] = $b['known'] < 1 ? 'none' : ($b['known'] < 20 ? 'early' : ($b['saved_units'] > 0 ? 'helped' : 'hurt'));
    $blocked[$k] = $b;
}
foreach ($flags as $k => $f) { $f['with'] = $round($f['with']); $f['without'] = $round($f['without']); $flags[$k] = $f; }

echo json_encode([
    'ok' => true, 'days' => $days, 'days_with_data' => count($usedDays), 'setups' => count($setups),
    'payout' => $payout, 'breakeven' => round(1 / (1 + $payout), 4),
    'taken' => $round($taken), 'blocked' => $blocked, 'flags' => $flags, 'invalid_runs' => $invalidOnly,
], JSON_UNESCAPED_UNICODE);
<?php
/**
 * FFLC price alert engine — Telegram + Tradeedify desktop app
 * ------------------------------------------------------------------
 * Replaces the old "price is near target" script.
 *
 * Rules (confirmed with Sai):
 *  - prediction_trade_data.trade_direction is the TRADE to take (UP / DOWN).
 *    UP  -> price comes DOWN to the level with RED candles; a red candle that
 *           closes BELOW the level with 3+ red in a row = take UP on next candle.
 *    DOWN-> mirror: GREEN candles up to the level, close ABOVE = take DOWN.
 *  - "Get ready" only when the last 2 closed candles are the breakout colour
 *    AND price is inside the zone (zone = ZONE_FACTOR x avg 5m candle size).
 *  - 3rd candle same colour but no break  -> "Not broken yet", keep watching.
 *  - Opposite candle before the break      -> "Run broken", counter resets,
 *    needs 2 fresh breakout-colour candles again. Level stays valid.
 *  - Monday and before-12:30 IST setups are NOT blocked, only tagged.
 *  - News rule (slide 25) shown on every message for that pair's currencies.
 *  - After a trade: result of the trade candle, and MTG1 if it lost.
 *
 * Run from cPanel cron every minute:
 *   * * * * * /usr/local/bin/php /home/USER/public_html/PATH/price_track_send_alerts.php
 * Each run loops for ~50 s and checks every 10 s, so alerts are near real time.
 */

declare(strict_types=1);
date_default_timezone_set('Asia/Kolkata');

/* ============================== CONFIG ============================== */

const LOOP_SECONDS        = 50;     // how long one cron run keeps checking
const CHECK_EVERY_SECONDS = 10;     // how often inside that loop
const CANDLE_SECONDS      = 300;    // 5-minute candles
const ZONE_FACTOR         = 0.30;   // zone = 30% of average candle size
const AVG_CANDLES         = 12;     // candles used for the average size
const MIN_RUN_FOR_READY   = 2;      // closed breakout-colour candles before "Get ready"
const MIN_RUN_FOR_TRADE   = 3;      // consecutive candles needed at the break
const DELETE_AFTER_SEC    = 120;    // auto-delete early-stage Telegram messages
const LONDON_OPEN_HM      = '12:30';
const TRADE_START_HM      = '12:30';  // TAKE signals only for entry candles from 12:30 IST ...
const TRADE_END_HM        = '21:30';  // ... up to (not including) 21:30 IST. Setups are still watched all day.
const MAX_TRADES_PER_RUN  = 100;
const WICK_MIN_RATIO      = 0.15;   // break-candle wick smaller than 15% of its range = "small wick"
const IMMEDIATE_MIN_CANDLES = 6;
const EARLY_TOUCH_WICK    = true;

// Safety: stale data / late signals
const STALE_CANDLE_SEC     = 600;   // newest confirmed candle closed more than 10 min ago -> pair data is stale
const STALE_PRICE_SEC      = 180;   // live price older than 3 min -> not used for GET READY
const MAX_SIGNAL_DELAY_SEC = 45;    // TAKE only if the break candle closed at most 45 s ago (entry window is 30 s)

// Safety: daily loss guard + cooldowns
const DAILY_MAX_FIRST_LOSSES = 0;   // daily stop OFF (set e.g. 2 to stop after 2 first-entry losses)
const DAILY_MAX_MTG_LOSSES   = 0;   // daily stop OFF (set e.g. 1 to stop after 1 MTG1 loss)
const COOLDOWN_SEC           = 900; // no new TAKE for 15 min after any loss
const PAIR_COOLDOWN_SEC      = 1800;// no new TAKE on the same pair for 30 min after a loss there
const PAYOUT                 = 0.85;// broker payout, for today's P&L in stake units   // run candles before the 3rd must not touch the level (true = wick counts, false = body only)    // slide 35: at least 6 candles before the breakout

const CHART_URL = 'https://tradeedify.in/livechart/?pair=';

// Where things live. The first path that exists is used.
function dataset_dirs(): array {
    $root = $_SERVER['DOCUMENT_ROOT'] ?? '';
    return array_filter([
        $root ? $root . '/dataset/dataset' : '',
        __DIR__ . '/dataset/dataset',
        __DIR__ . '/../dataset/dataset',
        __DIR__ . '/../../dataset/dataset',
        dirname(__DIR__, 2) . '/public_html/dataset/dataset',
    ]);
}
function app_data_dirs(): array {      // windows-app/notify_data (desktop app alerts + news cache)
    $root = $_SERVER['DOCUMENT_ROOT'] ?? '';
    return array_filter([
        $root ? $root . '/windows-app/notify_data' : '',
        __DIR__ . '/windows-app/notify_data',
        __DIR__ . '/../windows-app/notify_data',
        __DIR__ . '/../../windows-app/notify_data',
        dirname(__DIR__, 2) . '/public_html/windows-app/notify_data',
    ]);
}
const STATE_DIR = __DIR__ . '/fflc_state';

/* ============================ SMALL HELPERS ============================ */

function first_existing_dir(array $dirs): ?string {
    foreach ($dirs as $d) if ($d && is_dir($d)) return rtrim($d, '/');
    return null;
}

/** notify_data folder of the desktop app; created if windows-app exists but notify_data doesn't yet. */
function find_app_data_dir(): ?string {
    $d = first_existing_dir(app_data_dirs());
    if ($d) return $d;
    foreach (app_data_dirs() as $cand) {
        $wa = dirname($cand);
        if ($cand && is_dir($wa) && @mkdir($cand, 0755, true)) {
            @file_put_contents($cand . '/.htaccess', "Require all denied\nDeny from all\n");
            return rtrim($cand, '/');
        }
    }
    return null;
}

/** Tell the app WHY the engine stopped (shown instead of "not running"). */
function board_error(?string $appDataDir, string $msg): void {
    error_log('FFLC: ' . $msg);
    if ($appDataDir) write_json_atomic($appDataDir . '/fflc_board.json', ['updated_ts' => time(), 'error' => $msg, 'setups' => []]);
}
function read_json(string $file, $default) {
    if (!is_file($file)) return $default;
    $raw = @file_get_contents($file);
    $d = $raw ? json_decode($raw, true) : null;
    return is_array($d) ? $d : $default;
}
function write_json_atomic(string $file, array $data): void {
    $tmp = $file . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false) {
        @rename($tmp, $file);
    } else {
        @unlink($tmp);
    }
}
function norm_pair(string $p): string { return strtoupper(preg_replace('/[^A-Za-z]/', '', $p)); }
function pip_size(string $pair): float {
    $p = norm_pair($pair);
    if (strpos($p, 'JPY') !== false) return 0.01;
    if (strpos($p, 'XAU') !== false) return 0.1;
    if (strpos($p, 'XAG') !== false) return 0.01;
    return 0.0001;
}
function fmt_price(string $pair, float $v): string {
    $pip = pip_size($pair);
    return number_format($v, $pip >= 0.1 ? 2 : ($pip >= 0.01 ? 3 : 5), '.', '');
}
function pips(string $pair, float $diff): string { return number_format(abs($diff) / pip_size($pair), 1); }
function hm(int $ts): string {
    return (new DateTime('@' . $ts))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('H:i');
}
function spell_pair(string $pair): string {
    $p = norm_pair($pair);
    return strlen($p) === 6 ? implode(' ', str_split(substr($p, 0, 3))) . ' ' . implode(' ', str_split(substr($p, 3))) : $pair;
}

/* ============================== CANDLES ============================== */

/**
 * Today's + yesterday's 5m candles for a pair from dataset/dataset/{PAIR}/FX_{PAIR}-{IST date}.csv
 * CSV: time,open,high,low,close,"Pattern Alert",Volume  (time = unix seconds, candle open time)
 */
function load_candles(string $datasetDir, string $pair, int $now): array {
    $p = norm_pair($pair);
    $rows = [];
    foreach ([date('Y-m-d', $now - 86400), date('Y-m-d', $now)] as $day) {
        $file = "$datasetDir/$p/FX_$p-$day.csv";
        if (!is_file($file)) continue;
        $fh = @fopen($file, 'r');
        if (!$fh) continue;
        fgetcsv($fh);                                  // header
        while (($r = fgetcsv($fh)) !== false) {
            if (count($r) < 5 || !is_numeric($r[0])) continue;
            $t = (int)$r[0];
            $rows[$t] = ['t' => $t, 'o' => (float)$r[1], 'h' => (float)$r[2], 'l' => (float)$r[3], 'c' => (float)$r[4]];
        }
        fclose($fh);
    }
    ksort($rows);
    return array_values($rows);
}

/** Split into finished candles and the one still forming (if any). */
/** When was today's candle file last written? (a candle only counts as closed once the file was written after its close) */
function candle_file_mtime(string $datasetDir, string $pair, int $now): int {
    $p = norm_pair($pair);
    $f = "$datasetDir/$p/FX_$p-" . date('Y-m-d', $now) . '.csv';
    clearstatcache(true, $f);
    return is_file($f) ? (int)filemtime($f) : 0;
}

function split_candles(array $candles, int $now): array {
    $closed = [];
    $forming = null;
    foreach ($candles as $c) {
        if ($c['t'] + CANDLE_SECONDS <= $now) $closed[] = $c;
        elseif ($c['t'] <= $now) $forming = $c;
    }
    return [$closed, $forming];
}

function avg_size(array $closed): float {
    $last = array_slice($closed, -AVG_CANDLES);
    if (!$last) return 0.0;
    $sum = 0.0;
    foreach ($last as $c) $sum += $c['h'] - $c['l'];
    return $sum / count($last);
}

/* ================================ NEWS ================================ */

/**
 * News from the ForexFactory cache that events.php keeps in windows-app/notify_data.
 * Returns events touching this pair's currencies, with stars 1/2/3.
 */
function news_for_pair(?string $appDataDir, string $pair): array {
    if (!$appDataDir) return [];
    static $cache = null;
    if ($cache === null) {
        $d = read_json($appDataDir . '/ff_calendar_cache.json', []);
        $cache = is_array($d['events'] ?? null) ? $d['events'] : [];
    }
    $p = norm_pair($pair);
    $curs = [substr($p, 0, 3), substr($p, 3, 3)];
    $out = [];
    foreach ($cache as $ev) {
        $cur = strtoupper((string)($ev['country'] ?? ''));
        if (!in_array($cur, $curs, true)) continue;
        $stars = ['high' => 3, 'medium' => 2, 'low' => 1][strtolower((string)($ev['impact'] ?? ''))] ?? 0;
        if (!$stars) continue;
        try { $ts = (new DateTime((string)$ev['date']))->getTimestamp(); } catch (Throwable $e) { continue; }
        $out[] = ['ts' => $ts, 'stars' => $stars, 'name' => $cur . ' ' . ($ev['title'] ?? '')];
    }
    return $out;
}

/**
 * Slide 25: 1★ wait for news candle to close; 2★/3★ news candle + 2 (=3) if the news
 * candle broke the level, otherwise 5 (2★) / 8 (3★) candles including the news candle.
 * Returns a warning line or '' if no rule applies right now.
 */
function news_warning(array $news, int $now, ?bool $newsCandleBroke = null): string {
    $best = '';
    foreach ($news as $ev) {
        $candleStart = intdiv($ev['ts'], CANDLE_SECONDS) * CANDLE_SECONDS;
        $minsTo = (int)round(($ev['ts'] - $now) / 60);
        if ($ev['ts'] > $now) {
            if ($minsTo <= 15 && $ev['stars'] >= 1) {
                $best = str_repeat('★', $ev['stars']) . " {$ev['name']} in {$minsTo} min (" . hm($ev['ts']) . "). Don't enter before it.";
            }
            continue;
        }
        $need = $ev['stars'] === 1 ? 1 : (($newsCandleBroke === true) ? 3 : ($ev['stars'] === 2 ? 5 : 8));
        $done = (int)floor(($now - $candleStart) / CANDLE_SECONDS);    // closed candles since news candle start
        if ($done < $need) {
            $left = $need - $done;
            $best = str_repeat('★', $ev['stars']) . " {$ev['name']} at " . hm($ev['ts']) . ": wait {$need} candles incl. news candle ({$left} left).";
        }
    }
    return $best;
}

/* ============================ THE ENGINE ============================ */

/**
 * Feed ONE newly closed candle into a trade's state. Returns a list of events.
 * state: run, done, ready_for (forming candle ts we sent "get ready" for),
 *        alerted_in_run, trade_ts, result_sent, mtg_ts, mtg_sent
 */
/** Remember what each candle meant, for the app's setup chart (run numbers, bad touch, break, reset). */
function add_mark(array &$s, int $t, string $k, int $n = 0): void {
    $s['marks'][] = ['t' => $t, 'k' => $k, 'n' => $n];
    if (count($s['marks']) > 80) $s['marks'] = array_slice($s['marks'], -80);
}

/** Timeline of what the engine decided for this setup (used by the app's replay). */
function log_event(array &$s, string $e, int $t, array $extra = []): void {
    $s['log'][] = ['t' => $t, 'e' => $e] + $extra;
    if (count($s['log']) > 60) $s['log'] = array_slice($s['log'], -60);
}

function min_run_trade(): int { return (int)($GLOBALS['FFLC_MIN_RUN'] ?? MIN_RUN_FOR_TRADE); }

/**
 * Feed ONE newly closed candle into a trade's state.
 *
 * FFLC confirmation rule:
 * - UP   = RED candles; candle close must be BELOW the level.
 * - DOWN = GREEN candles; candle close must be ABOVE the level.
 * - A trade is confirmed only after 3 consecutive breakout-colour candles,
 *   with the 3rd candle closing beyond the level.
 * - The level may ONLY be closed past by the 3rd (or later) candle of the run.
 *   A breakout-colour candle that closes beyond the level with fewer than
 *   3 candles in the run is an EARLY break: the setup is used up, no signal,
 *   and nothing after it counts as a win or loss.
 * - An opposite-colour candle before confirmation resets the run.
 * - An opposite-colour candle that closes beyond the level before confirmation
 *   consumes/closes the setup.
 * - Once TAKE is confirmed, the next candle is the trade/result candle; it is
 *   not allowed to invalidate the already-confirmed setup.
 */
function on_candle_closed(array &$s, array $trade, array $c): array {
    $up = $trade['dir'] === 'UP';
    $level = (float)$trade['level'];
    $events = [];

    // A setup that was consumed without a signal: track only the hypothetical
    // next candle result for the rules report, then leave it dead.
    if (!empty($s['dead'])) {
        if (!empty($s['hyp_ts']) && !isset($s['hyp_result']) && $c['t'] === $s['hyp_ts']) {
            $win = $up ? $c['c'] > $c['o'] : $c['c'] < $c['o'];
            $s['hyp_result'] = $win ? 'win' : 'loss';
            if (!$win) $s['hyp_mtg_ts'] = $c['t'] + CANDLE_SECONDS;
        } elseif (!empty($s['hyp_mtg_ts']) && !isset($s['hyp_mtg']) && $c['t'] === $s['hyp_mtg_ts']) {
            $win = $up ? $c['c'] > $c['o'] : $c['c'] < $c['o'];
            $s['hyp_mtg'] = $win ? 'win' : 'loss';
        }
        return [];
    }

    // Results of an already-confirmed trade. C4 is the result candle and must
    // not be interpreted as a new run/reset for the confirmed setup.
    if (!empty($s['done'])) {
        if (!empty($s['wait_ts']) && empty($s['wait_done']) && $c['t'] === $s['wait_ts']) {
            // small-wick break: the 1-candle wait is over, entry is the next candle
            $s['wait_done'] = true;
            $events[] = ['type' => 'take', 'candle' => $c, 'run' => $s['run'], 'checks' => $s['checks'], 'after_wait' => true];
            log_event($s, 'take_wait', $c['t'] + CANDLE_SECONDS);
        } elseif (!empty($s['trade_ts']) && empty($s['result_sent']) && $c['t'] === $s['trade_ts']) {
            $win = $up ? $c['c'] > $c['o'] : $c['c'] < $c['o'];
            $s['result_sent'] = true;
            $s['result'] = $win ? 'win' : 'loss';
            $events[] = ['type' => $win ? 'win' : 'loss', 'candle' => $c];
            log_event($s, $win ? 'win' : 'loss', $c['t'] + CANDLE_SECONDS);
            if (!$win) $s['mtg_ts'] = $c['t'] + CANDLE_SECONDS;
        } elseif (!empty($s['mtg_ts']) && empty($s['mtg_sent']) && $c['t'] === $s['mtg_ts']) {
            $win = $up ? $c['c'] > $c['o'] : $c['c'] < $c['o'];
            $s['mtg_sent'] = true;
            $s['mtg_result'] = $win ? 'win' : 'loss';
            $events[] = ['type' => $win ? 'mtg_win' : 'mtg_loss', 'candle' => $c];
            log_event($s, $win ? 'mtg_win' : 'mtg_loss', $c['t'] + CANDLE_SECONDS);
        }
        foreach ($events as $e) {
            $s['last_event'] = $e['type'];
            $s['last_event_ts'] = $c['t'] + CANDLE_SECONDS;
        }
        return $events;
    }

    $breakColour = $up
        ? ($c['c'] < $c['o'])   // UP setup: RED
        : ($c['c'] > $c['o']);  // DOWN setup: GREEN

    $beyond = $up
        ? ($c['c'] < $level)   // UP: close below level
        : ($c['c'] > $level);  // DOWN: close above level

    if ($breakColour) {
        $s['run'] = (int)($s['run'] ?? 0) + 1;

        if ($s['run'] >= min_run_trade() && $beyond) {
            add_mark($s, $c['t'], 'break', $s['run']);

            $s['done'] = true;
            $s['trade_ts'] = $c['t'] + CANDLE_SECONDS;
            $s['checks'] = break_checks($trade, $c);

            if (!empty($s['checks']['small_wick'])) {
                // Rule: small/no wick on the level side -> do NOT enter next candle, wait 1 candle.
                $s['wait_ts'] = $c['t'] + CANDLE_SECONDS;      // the candle we sit out
                $s['trade_ts'] = $c['t'] + 2 * CANDLE_SECONDS; // entry candle moves one later
                $events[] = ['type' => 'wait', 'candle' => $c, 'run' => $s['run'], 'checks' => $s['checks']];
            } else {
                $events[] = [
                    'type' => 'take',
                    'candle' => $c,
                    'run' => $s['run'],
                    'checks' => $s['checks']
                ];
            }
} elseif ($beyond) {
    // Closed past the level in the breakout direction but run < 3.
    // Don't kill the setup — just mark it and keep watching.
    // The next candle might be the 3rd same-colour candle and become the valid break.
    add_mark($s, $c['t'], 'nb', $s['run']);   // treat same as "not broken yet"
    // no 'early_touch', no dead — setup stays alive
} else {
            add_mark(
                $s,
                $c['t'],
                $s['run'] >= min_run_trade() ? 'nb' : 'run',
                $s['run']
            );

            if (($s['ready_for'] ?? null) === $c['t']) {
                $events[] = [
                    'type' => 'not_broken',
                    'candle' => $c,
                    'run' => $s['run']
                ];
            }
        }
    } else {
        // Opposite colour before confirmation resets the consecutive run.
        $oldRun = (int)($s['run'] ?? 0);
        if ($oldRun > 0) {
            add_mark($s, $c['t'], 'reset', $oldRun);
        }

        if ($oldRun > 0 && !empty($s['alerted_in_run'])) {
            $events[] = [
                'type' => 'run_broken',
                'candle' => $c,
                'run' => $oldRun
            ];
            $s['resets'] = ($s['resets'] ?? 0) + 1;
        }

        $s['run'] = 0;
        $s['run_bad'] = false;
        $s['alerted_in_run'] = false;
    }

    // Only an opposite-colour candle closing beyond the level BEFORE
    // confirmation consumes the setup.
    if (empty($s['done']) && !$breakColour && $beyond) {
        $s['dead'] = true;
        $s['dead_ts'] = $c['t'];
        $s['hyp_ts'] = $c['t'] + CANDLE_SECONDS;

        $last = !empty($s['marks']) ? end($s['marks']) : null;
        if (!$last || $last['t'] !== $c['t'] || $last['k'] !== 'bad') {
            add_mark($s, $c['t'], 'bad', 0);
        }

        $events = [[
            'type' => 'setup_dead',
            'candle' => $c,
            'run' => $s['run']
        ]];
    }

    foreach ($events as $e) {
        $s['last_event'] = $e['type'];
        $s['last_event_ts'] = $c['t'] + CANDLE_SECONDS;
        log_event($s, $e['type'], $c['t'] + CANDLE_SECONDS, ['n' => $e['run'] ?? 0]);
    }

    return $events;
}

/**
 * Inform-only checks on the candle that broke the level.
 *  - wick: slide 5-8 "small/no wick on the level side -> wait 1 candle"
 *  - immediate reversal: slide 35/37/52 "at least 6 candles before the breakout"
 */
function break_checks(array $trade, array $c): array {
    $up = $trade['dir'] === 'UP';
    $range = max($c['h'] - $c['l'], 1e-9);
    $wick = $up ? (min($c['o'], $c['c']) - $c['l']) : ($c['h'] - max($c['o'], $c['c']));
    $smallWick = $wick < $range * WICK_MIN_RATIO || $wick < pip_size($trade['pair']) * 0.2;
    $before = $trade['setup_ts'] > 0 ? intdiv($c['t'] - $trade['setup_ts'], CANDLE_SECONDS) : null;
    $immediate = $before !== null && $before < IMMEDIATE_MIN_CANDLES;
    return [
        'wick_pips' => round($wick / pip_size($trade['pair']), 1),
        'small_wick' => $smallWick,
        'candles_before' => $before,
        'immediate' => $immediate,
    ];
}

/** Called on every check: is the forming candle in the zone with 2+ closed breakout candles? */
function on_live_tick(array &$s, array $trade, ?array $forming, ?float $livePrice, float $zone): array {
    if ($s['done'] || !empty($s['dead']) || !empty($s['run_bad']) || $s['run'] < MIN_RUN_FOR_READY || !$forming) return [];
    if (($s['ready_for'] ?? null) === $forming['t']) return [];
    $price = $livePrice ?? $forming['c'];
    $up = $trade['dir'] === 'UP';
    $level = $trade['level'];
    $inZone = abs($price - $level) <= $zone || ($up ? $price < $level : $price > $level);
    if (!$inZone) return [];
    $s['ready_for'] = $forming['t'];
    $s['alerted_in_run'] = true;
    log_event($s, 'ready', min(time(), $forming['t'] + CANDLE_SECONDS - 1), ['n' => $s['run']]);
    return [['type' => 'ready', 'candle' => $forming, 'price' => $price, 'run' => $s['run']]];
}

const STATE_VERSION = 9;  // bump when the rules change: older saved states are rebuilt silently

function new_state(): array {
    return ['v' => STATE_VERSION, 'run' => 0, 'done' => false, 'ready_for' => null, 'alerted_in_run' => false,
            'trade_ts' => null, 'result_sent' => false, 'mtg_ts' => null, 'mtg_sent' => false,
            'last_ts' => 0, 'inited' => false, 'resets' => 0, 'last_event' => null, 'last_event_ts' => null, 'checks' => null];
}

/* ============================== MESSAGES ============================== */

/** Build [title, plain text, telegram html, spoken text, sound, keep] for one event. */
function build_message(array $ev, array $trade, int $now, string $newsLine, string $tags): array {
    $pair = $trade['pair'];
    $dir = $trade['dir'];
    $lvl = fmt_price($pair, $trade['level']);
    $colour = $dir === 'UP' ? 'red' : 'green';
    $side = $dir === 'UP' ? 'BELOW' : 'ABOVE';
    $c = $ev['candle'];
    $next = hm($c['t'] + CANDLE_SECONDS);
    $sp = spell_pair($pair);
    $dirWord = $dir === 'UP' ? 'up' : 'down';

    switch ($ev['type']) {
        case 'ready':
            $title = "⚡ GET READY · $pair $dir";
            $lines = [
                "{$ev['run']} $colour candles closed. Price " . fmt_price($pair, $ev['price']) .
                " is " . pips($pair, $ev['price'] - $trade['level']) . " pips from level $lvl.",
                "If this " . hm($c['t']) . " candle closes $side $lvl → take $dir on the $next candle.",
            ];
            $spoken = "Get ready. $sp, $dirWord setup. Price at the level. If this candle closes " . strtolower($side) . " the level, take $dirWord.";
            $sound = 'alarm'; $keep = false;
            break;
        case 'not_broken':
            $title = "⏳ NOT BROKEN YET · $pair $dir";
            $lines = [
                hm($c['t']) . " closed $colour at " . fmt_price($pair, $c['c']) . ", not $side level $lvl.",
                "$colour run = {$ev['run']}, setup still alive. Don't enter. Watching the " . hm($c['t'] + CANDLE_SECONDS) . " candle.",
            ];
            $spoken = "$sp not broken yet. Keep watching.";
            $sound = 'beep'; $keep = false;
            break;
        case 'early_touch':
    $title = "❌ NOT VALID · $pair $dir";
    $lines = [
        hm($c['t']) . " closed $colour at " . fmt_price($pair, $c['c']) . ", $side level $lvl on candle {$ev['run']} of the run. Level must break on the 3rd candle.",
        "Level is used up. No trade from this setup.",
    ];
    $spoken = "$sp not valid. Level broken too early. No trade.";
    $sound = 'beep';
    $keep = false;
    break;
        case 'setup_dead':
            $title = "❌ SETUP CLOSED · $pair $dir";
            $lines = [
                hm($c['t']) . " closed " . fmt_price($pair, $c['c']) . " past level $lvl without a valid 3-candle run.",
                "Level is used up. No trade from this setup.",
            ];
            $spoken = "$sp setup closed. Level broken without a signal.";
            $sound = 'beep'; $keep = false;
            break;
        case 'run_broken':
            $opp = $dir === 'UP' ? 'GREEN' : 'RED';
            $title = "❌ RUN BROKEN · $pair $dir";
            $lines = [
                hm($c['t']) . " closed $opp at " . fmt_price($pair, $c['c']) . " before the level broke. No trade.",
                "Level $lvl still valid. Waiting for 2 new $colour candles.",
            ];
            $spoken = "$sp run broken. No trade. Waiting again.";
            $sound = 'beep'; $keep = false;
            break;
        case 'wait':
            $ck = $ev['checks'] ?? [];
            $sideWord = $dir === 'UP' ? 'lower' : 'upper';
            $title = "⏳ WAIT 1 CANDLE · $pair $dir";
            $lines = [
                hm($c['t']) . " candle ({$ev['run']} $colour in a row) broke level $lvl, closed " . fmt_price($pair, $c['c']) . ".",
                "Small/no $sideWord wick ({$ck['wick_pips']} pips). Don't enter on the $next candle.",
                "Sit out the $next candle. If nothing changes, I'll send TAKE at " . hm($c['t'] + 2 * CANDLE_SECONDS) . " for that candle.",
            ];
            $spoken = "Wait one candle. $sp, $dirWord setup. Level broken with a small wick. Do not enter yet.";
            $sound = 'alarm'; $keep = true;
            break;
        case 'take':
            $title = "✅ TAKE $dir NOW · $pair";
            $lines = [
                hm($c['t']) . " candle ({$ev['run']} $colour in a row) closed " . fmt_price($pair, $c['c']) . ", $side level $lvl.",
                "Enter $dir on the $next candle, 5 min expiry.",
                "Check the close on Quotex first.",
            ];
            $spoken = "Take $dirWord now. $sp. Level broken with {$ev['run']} candles. Check Quotex.";
            $ck = $ev['checks'] ?? [];
            $sideWord = $dir === 'UP' ? 'lower' : 'upper';
            if (!empty($ev['after_wait'])) {
                $lines = [
                    "1-candle wait done (" . hm($c['t']) . " closed " . fmt_price($pair, $c['c']) . ").",
                    "Enter $dir on the $next candle, 5 min expiry.",
                    "Check the close on Quotex first.",
                ];
                $spoken = "Wait over. Take $dirWord now. $sp. Check Quotex.";
            } elseif (!empty($ck['small_wick'])) {
                $lines[] = "⚠️ WICK: break candle has a small/no $sideWord wick ({$ck['wick_pips']} pips). Your rule: wait 1 more candle.";
                $spoken .= ' Warning, small wick. Your rule says wait one candle.';
            } else {
                $lines[] = "✔ Wick OK: {$ck['wick_pips']} pips $sideWord wick on the break candle.";
            }
            if (!empty($ck['immediate'])) {
                $lines[] = "⚠️ IMMEDIATE REVERSAL: only {$ck['candles_before']} candles since the setup (rule: 6+, trade on the 7th).";
                $spoken .= ' Warning, immediate reversal, fewer than six candles.';
            }
            $sound = 'alarm'; $keep = true;
            break;
        case 'win':
        case 'loss':
            $won = $ev['type'] === 'win';
            $title = ($won ? '🏆 WIN' : '🔻 LOSS') . " · $pair $dir";
            $lines = [hm($c['t']) . " closed " . fmt_price($pair, $c['c']) . " (open " . fmt_price($pair, $c['o']) . ")."];
            if (!$won) $lines[] = "MTG1 is the " . hm($c['t'] + CANDLE_SECONDS) . " candle if you use martingale.";
            $spoken = "$sp " . ($won ? 'win' : 'loss') . ".";
            $sound = 'chime'; $keep = true;
            break;
        default:  // mtg_win / mtg_loss
            $won = $ev['type'] === 'mtg_win';
            $title = ($won ? '🏆 MTG1 WIN' : '🔻 MTG1 LOSS') . " · $pair $dir";
            $lines = [hm($c['t']) . " closed " . fmt_price($pair, $c['c']) . "."];
            $spoken = "$sp martingale one " . ($won ? 'win' : 'loss') . ".";
            $sound = 'chime'; $keep = true;
    }

    if ($tags) $lines[] = $tags;
    if ($newsLine && in_array($ev['type'], ['ready', 'not_broken', 'take', 'wait'], true)) {
        $lines[] = "⚠️ NEWS: $newsLine";
        $spoken .= ' Warning, news rule active.';
    }

    $plain = implode("\n", $lines);
    $html  = '<b>' . htmlspecialchars($title) . '</b>' . "\n\n" . htmlspecialchars($plain) .
             "\n\n" . '<a href="' . htmlspecialchars(CHART_URL . rawurlencode(norm_pair($pair))) . '">View chart</a>' .
             "\nLevel: <code>$lvl</code> · Trade ID: <code>" . htmlspecialchars((string)$trade['id']) . '</code>';
    return [$title, $plain, $html, $spoken, $sound, $keep];
}

function tags_for(int $now): string {
    return (int)date('N', $now) === 1 ? '⚠️ Today is Monday, be careful.' : '';
}

/** Is a candle starting at $ts inside your trading hours (IST)? */
function in_trade_window(int $ts): bool {
    // Force IST explicitly — never rely on the global timezone default, which cron can override.
    $hm = (new DateTime('@' . $ts))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('H:i');
    return $hm >= TRADE_START_HM && $hm < TRADE_END_HM;
}

function skipped_message(array $ev, array $trade, string $reason = 'hours', string $detail = ''): array {
    $pair = $trade['pair']; $dir = $trade['dir'];
    $entry = hm($ev['candle']['t'] + CANDLE_SECONDS);
    $lvl = fmt_price($pair, $trade['level']);
    switch ($reason) {
        case 'late':
            $title = "⏸ MISSED · $pair $dir";
            $plain = "Level $lvl broke on the " . hm($ev['candle']['t']) . " candle, but the data arrived $detail late. The entry window ($entry) is gone. Don't chase it.";
            $spoken = "$pair signal missed, data arrived late. Don't enter.";
            break;
        case 'locked':
            $title = "🛑 BLOCKED · $pair $dir";
            $plain = "Level $lvl broke, but today's loss limit is reached ($detail). No more trades today.";
            $spoken = "$pair signal blocked. Daily loss limit reached.";
            break;
        case 'cooldown':
            $title = "🧊 COOLDOWN · $pair $dir";
            $plain = "Level $lvl broke, but you're in a cooldown after a loss ($detail). Skip this one.";
            $spoken = "$pair signal skipped. Cooldown after a loss.";
            break;
        default:
            $title = "⏸ OUTSIDE HOURS · $pair $dir";
            $plain = "Level $lvl broke, but the entry candle ($entry) is outside your trading hours (" .
                     TRADE_START_HM . "–" . TRADE_END_HM . " IST). Skipped, don't trade it.";
            $spoken = "$pair outside trading hours, skipped.";
    }
    $html = '<b>' . htmlspecialchars($title) . "</b>\n\n" . htmlspecialchars($plain);
    return [$title, $plain, $html, $spoken, 'beep', false];
}

/** Today's results from the saved state: W/L, P&L in stake units, loss limit and cooldowns. */
function day_guard(array $state, int $now): array {
    $m = (1 + PAYOUT) / PAYOUT;                     // MTG1 stake that recovers the loss + 1 unit profit
    $g = ['trades' => 0, 'wins' => 0, 'losses' => 0, 'pending' => 0, 'first_losses' => 0, 'mtg_losses' => 0,
          'pl' => 0.0, 'last_loss' => 0, 'pair_loss' => []];
    foreach ($state as $s) {
        if (!is_array($s) || empty($s['done']) || !empty($s['skipped']) || empty($s['trade_ts']) || empty($s['result'])) continue;
        $pair = $s['pair'] ?? '';
        $g['trades']++;
        if ($s['result'] === 'win') { $g['wins']++; $g['pl'] += PAYOUT; continue; }
        // first entry lost
        $g['first_losses']++;
        $lt = $s['trade_ts'] + CANDLE_SECONDS;
        if (($s['mtg_result'] ?? null) === 'win')      { $g['wins']++; $g['pl'] += -1 + $m * PAYOUT; }
        elseif (($s['mtg_result'] ?? null) === 'loss') { $g['losses']++; $g['mtg_losses']++; $g['pl'] += -1 - $m; $lt += CANDLE_SECONDS; }
        else                                             { $g['pending']++; $g['pl'] += -1; }
        $g['last_loss'] = max($g['last_loss'], $lt);
        if ($pair !== '') $g['pair_loss'][$pair] = max($g['pair_loss'][$pair] ?? 0, $lt);
    }
    $g['pl'] = round($g['pl'], 2);
    $mtgHit   = DAILY_MAX_MTG_LOSSES > 0 && $g['mtg_losses'] >= DAILY_MAX_MTG_LOSSES;      // 0 = off
    $firstHit = DAILY_MAX_FIRST_LOSSES > 0 && $g['first_losses'] >= DAILY_MAX_FIRST_LOSSES;
    $g['locked'] = $mtgHit || $firstHit;
    $g['lock_reason'] = $mtgHit ? "{$g['mtg_losses']} MTG1 loss" : ($firstHit ? "{$g['first_losses']} losses" : '');
    $g['cooldown_until'] = $g['last_loss'] && $g['last_loss'] + COOLDOWN_SEC > $now ? $g['last_loss'] + COOLDOWN_SEC : null;
    $pc = [];
    foreach ($g['pair_loss'] as $p => $t) if ($t + PAIR_COOLDOWN_SEC > $now) $pc[$p] = $t + PAIR_COOLDOWN_SEC;
    $g['pair_cooldown'] = $pc;
    unset($g['pair_loss']);
    return $g;
}

/** Why a new TAKE on this pair is not allowed right now ('' = allowed). */
function guard_block(array $g, string $pair, int $now, string &$detail): string {
    if ($g['locked']) { $detail = $g['lock_reason'] . ' today'; return 'locked'; }
    if (!empty($g['cooldown_until']) && $g['cooldown_until'] > $now) { $detail = 'until ' . hm($g['cooldown_until']); return 'cooldown'; }
    if (!empty($g['pair_cooldown'][$pair]) && $g['pair_cooldown'][$pair] > $now) { $detail = "$pair until " . hm($g['pair_cooldown'][$pair]); return 'cooldown'; }
    return '';
}

/* ============================== DELIVERY ============================== */

function telegram(string $token, string $method, array $data, int $timeout = 6): ?array {
    if ($token === '') return null;
    $ch = curl_init('https://api.telegram.org/bot' . $token . '/' . $method);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($data),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => $timeout,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    $d = $res ? json_decode((string)$res, true) : null;
    return is_array($d) ? $d : null;
}

function send_to_telegram(string $token, array $chatIds, string $html, bool $keep, string $queueFile): void {
    foreach ($chatIds as $chat) {
        $r = telegram($token, 'sendMessage', [
            'chat_id' => $chat, 'text' => $html, 'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true',
        ]);
        if (!$keep && !empty($r['ok']) && !empty($r['result']['message_id'])) {
            $q = read_json($queueFile, []);
            $q[] = ['chat_id' => (string)$chat, 'message_id' => (int)$r['result']['message_id'], 'delete_at' => time() + DELETE_AFTER_SEC];
            write_json_atomic($queueFile, array_slice($q, -1000));
        }
        usleep(120000);
    }
}

function process_delete_queue(string $token, string $queueFile): void {
    $q = read_json($queueFile, []);
    if (!$q) return;
    $keep = [];
    foreach ($q as $it) {
        if (($it['delete_at'] ?? 0) > time()) { $keep[] = $it; continue; }
        telegram($token, 'deleteMessage', ['chat_id' => $it['chat_id'], 'message_id' => $it['message_id']], 4);
        usleep(80000);
    }
    write_json_atomic($queueFile, $keep);
}

/** Add the alert to the desktop app feed (windows-app/notify_data/messages.json), same format as notify.php */
function send_to_app(?string $appDataDir, string $title, string $plain, string $spoken, string $sound): void {
    if (!$appDataDir) return;
    $file = $appDataDir . '/messages.json';
    $fp = @fopen($file, 'c+');
    if (!$fp) return;
    flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $d = $raw ? json_decode($raw, true) : null;
    if (!is_array($d) || !isset($d['messages'])) $d = ['last_id' => 0, 'messages' => []];
    $d['last_id']++;
    $d['messages'][] = [
        'id' => $d['last_id'], 'title' => $title, 'message' => $plain, 'sound' => $sound,
        'speak' => true, 'repeat' => 1, 'rate' => 'normal', 'spokenText' => $spoken,
        'time' => date('Y-m-d H:i:s'), 'source' => 'fflc',
    ];
    $d['messages'] = array_slice($d['messages'], -200);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
}

/* ============================== DATABASE ============================== */

function db_trades(mysqli $conn): array {
    // Same "today" rule as the old script (IST).
    // signal_generation_ist is stored in IST: compare it with today's IST date range directly
    // (no CONVERT_TZ on the column, so MySQL can use the index on signal_generation_ist).
    $todayIst = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $sql = "SELECT raw_trade_id, pair_name, price_target, trade_direction,
                   signal_generation_ist AS setup_ist
            FROM prediction_trade_data
            WHERE signal_generation_ist >= '{$todayIst} 00:00:00'
              AND signal_generation_ist <  DATE_ADD('{$todayIst} 00:00:00', INTERVAL 1 DAY)
            ORDER BY raw_trade_id ASC LIMIT " . (int)MAX_TRADES_PER_RUN;
    $out = [];
    if ($res = $conn->query($sql)) {
        while ($r = $res->fetch_assoc()) {
            $dir = strtoupper(trim((string)$r['trade_direction']));
            $dir = in_array($dir, ['UP', 'BUY', 'CALL'], true) ? 'UP' : (in_array($dir, ['DOWN', 'SELL', 'PUT'], true) ? 'DOWN' : '');
            $lvl = (float)$r['price_target'];
            if ($dir === '' || $lvl <= 0 || trim((string)$r['pair_name']) === '') continue;
            $out[] = [
                'id' => (string)$r['raw_trade_id'], 'pair' => trim((string)$r['pair_name']),
                'dir' => $dir, 'level' => $lvl,
                'setup_ts' => strtotime((string)$r['setup_ist']) ?: 0,      // parsed as IST (script timezone)
            ];
        }
        $res->free();
    } else {
        error_log('FFLC: trades query failed: ' . $conn->error);
    }
    return $out;
}

function db_prices(mysqli $conn, array $pairs): array {
    if (!$pairs) return [];
    $in = implode(',', array_map(fn($p) => "'" . $conn->real_escape_string($p) . "'", $pairs));
    $sql = "SELECT p.pair_name, p.current_price, TIMESTAMPDIFF(SECOND, p.updated_at, NOW()) AS age FROM live_price_data p
            WHERE p.pair_name IN ($in)
              AND NOT EXISTS (SELECT 1 FROM live_price_data n WHERE n.pair_name = p.pair_name AND n.updated_at > p.updated_at)";
    $out = [];
    if ($res = $conn->query($sql)) {
        while ($r = $res->fetch_assoc()) $out[$r['pair_name']] = ['price' => (float)$r['current_price'], 'age' => $r['age'] === null ? null : (int)$r['age']];
        $res->free();
    }
    return $out;
}

function db_chat_ids(mysqli $conn): array {
    $out = [];
    if ($res = $conn->query("SELECT DISTINCT chat_id FROM telegram_users WHERE chat_id IS NOT NULL AND chat_id <> ''")) {
        while ($r = $res->fetch_assoc()) $out[] = trim((string)$r['chat_id']);
        $res->free();
    }
    return array_values(array_unique(array_filter($out)));
}

/* ================================ MAIN ================================ */

/**
 * One check: for every trade, feed new closed candles + the live tick, deliver events.
 * $deliver(callable) receives (event, trade, title, plain, html, spoken, sound, keep).
 */
function run_check(array $trades, array $prices, string $datasetDir, ?string $appDataDir, array &$state, int $now, callable $deliver, ?array &$board = null, ?array &$meta = null): void {
    $board = [];
    $stalePairs = [];
    $guard = day_guard($state, $now);
    foreach ($trades as $trade) {
        // only setups saved inside trading hours (12:30–21:30 IST): others are ignored completely
        if ($trade['setup_ts'] && !in_trade_window($trade['setup_ts'])) continue;
        $id = $trade['id'];
        if (!isset($state[$id]) || ($state[$id]['v'] ?? 1) < STATE_VERSION) $state[$id] = new_state();
        $s = &$state[$id];

        $s['pair'] = $trade['pair'];
        $candles = load_candles($datasetDir, $trade['pair'], $now);
        [$closed, $forming] = split_candles($candles, $now);
        // stale-data protection: a candle is only "closed" once a newer candle exists or the file was written after it closed
        $mtime = candle_file_mtime($datasetDir, $trade['pair'], $now);
        $lastRowT = $candles ? max(array_column($candles, 't')) : 0;
        $closed = array_values(array_filter($closed, fn($c) => $c['t'] < $lastRowT || $mtime >= $c['t'] + CANDLE_SECONDS));
        if (!$closed) { unset($s); continue; }
        $dataAge = $now - (end($closed)['t'] + CANDLE_SECONDS);        // seconds since the newest confirmed candle closed
        $candleStale = $dataAge > STALE_CANDLE_SEC;
        if ($candleStale) $stalePairs[$trade['pair']] = end($closed)['t'];

        // first time we see this setup: catch up silently from the setup time
        if (!$s['inited']) {
            $from = $trade['setup_ts'] ?: strtotime('today', $now);
            log_event($s, 'setup', $from);
            foreach ($closed as $c) {
                if ($c['t'] < $from) continue;
                on_candle_closed($s, $trade, $c);
            }
            $s['last_ts'] = end($closed)['t'];
            $s['inited'] = true;
            $s['ready_for'] = null;
            if ($s['done'] && !empty($s['trade_ts']) && !in_trade_window($s['trade_ts'])) $s['skipped'] = true;
        }

        $news = news_for_pair($appDataDir, $trade['pair']);
        $tags = tags_for($now);

        // newly closed candles, in order
        foreach ($closed as $c) {
            if ($c['t'] <= $s['last_ts']) continue;
            $s['last_ts'] = $c['t'];
            foreach (on_candle_closed($s, $trade, $c) as $ev) {
                $entryTs = $c['t'] + CANDLE_SECONDS;
                if (!empty($ev['after_wait']) && !empty($s['skipped'])) continue;   // already skipped at the WAIT step
                if ($ev['type'] === 'take' || $ev['type'] === 'wait') {
                    // why this TAKE can't be traded: outside hours, data late, loss limit, cooldown
                    // (a WAIT's real entry candle is one later, so check hours on that one)
                    $detail = '';
                    $delay = $now - $entryTs;
                    $hoursTs = $ev['type'] === 'wait' ? $entryTs + CANDLE_SECONDS : $entryTs;
                    $reason = !in_trade_window($hoursTs) ? 'hours'
                        : ($delay > MAX_SIGNAL_DELAY_SEC ? 'late' : guard_block($guard, $trade['pair'], $now, $detail));
                    if ($reason === 'late') $detail = $delay >= 120 ? round($delay / 60) . ' min' : "$delay s";
                    if ($reason !== '') {
                        $s['skipped'] = true;
                        $s['skip_reason'] = $reason;
                        $s['last_event'] = 'skipped';
                        $s['last_event_ts'] = $now;
                        log_event($s, 'skipped', $now, ['r' => $reason]);
                        $deliver(['type' => 'skipped'] + $ev, $trade, ...skipped_message($ev, $trade, $reason, $detail));
                        continue;
                    }
                    $s['signal_delay'] = $delay;
                }
                // results of trades we really took update today's guard straight away
                if (in_array($ev['type'], ['win', 'loss', 'mtg_win', 'mtg_loss'], true) && empty($s['skipped'])) {
                    unset($s);
                    $guard = day_guard($state, $now);
                    $s = &$state[$id];
                }
                if (!empty($s['skipped'])) continue;            // results of a skipped trade: silent (board still shows them)
                if (in_array($ev['type'], ['not_broken', 'early_touch', 'run_broken', 'setup_dead'], true) && !in_trade_window($entryTs)) continue;
                $broke = in_array($ev['type'], ['take', 'wait'], true) ? true : null;
                $msg = build_message($ev, $trade, $now, news_warning($news, $now, $broke), $tags);
                $deliver($ev, $trade, ...$msg);
            }
        }

        // live tick on the forming candle
        $zone = max(ZONE_FACTOR * avg_size($closed), pip_size($trade['pair']) * 0.3);
        $pr = $prices[$trade['pair']] ?? null;
        $priceAge = $pr['age'] ?? null;
        $live = ($pr && ($priceAge === null || $priceAge <= STALE_PRICE_SEC)) ? $pr['price'] : null;   // stale price is not used
        $noReady = $candleStale || ($live === null && (!$forming || $mtime < $now - STALE_PRICE_SEC));
        $gd = '';
        if (guard_block($guard, $trade['pair'], $now, $gd) !== '') $noReady = true;   // locked / cooldown: no GET READY noise
        foreach ($noReady ? [] : on_live_tick($s, $trade, $forming, $live, $zone) as $ev) {
            if (!in_trade_window($ev['candle']['t'] + CANDLE_SECONDS)) continue;   // no GET READY outside hours
            $msg = build_message($ev, $trade, $now, news_warning($news, $now), $tags);
            $deliver($ev, $trade, ...$msg);
        }
        $row = board_entry($s, $trade, $forming, $live ?? ($forming['c'] ?? end($closed)['c']), $zone, $now, news_warning($news, $now), $tags);
        $row['stale'] = $candleStale;
        $row['data_age'] = $dataAge;
        $row['price_age'] = $priceAge;
        $board[] = $row;
        unset($s);
    }
    $meta = ['guard' => $guard, 'stale_pairs' => $stalePairs];
}

/** One row for the app's live setups board. */
function board_entry(array $s, array $trade, ?array $forming, float $price, float $zone, int $now, string $newsLine, string $tags): array {
    $pip = pip_size($trade['pair']);
    $formingTs = $forming['t'] ?? (intdiv($now, CANDLE_SECONDS) * CANDLE_SECONDS);
    $outside = !in_trade_window($formingTs + CANDLE_SECONDS);
    if (!empty($s['skipped'])) {
        $status = 'skipped';
    } elseif ($s['done']) {
        $status = !empty($s['mtg_result']) ? 'mtg_' . $s['mtg_result'] : ($s['result'] ?? 'traded');
    } elseif (($s['ready_for'] ?? null) === $formingTs && !$outside) {
        $status = 'ready';
    } elseif (!empty($s['dead'])) {
        $status = 'dead';
    } elseif (!empty($s['run_bad'])) {
        $status = 'invalid';
    } elseif ($s['run'] >= MIN_RUN_FOR_READY) {
        $status = 'armed';
    } else {
        $status = ($s['last_event'] ?? '') === 'run_broken' && $s['run'] === 0 ? 'reset' : 'watching';
    }
    return [
        'id' => $trade['id'], 'pair' => $trade['pair'], 'dir' => $trade['dir'],
        'level' => $trade['level'], 'level_txt' => fmt_price($trade['pair'], $trade['level']),
        'price' => $price, 'price_txt' => fmt_price($trade['pair'], $price),
        'distance_pips' => round(($price - $trade['level']) / $pip, 1),
        'zone_pips' => round($zone / $pip, 1),
        'run' => $s['run'], 'need' => MIN_RUN_FOR_TRADE, 'resets' => $s['resets'] ?? 0,
        'status' => $status,
        'skip_reason' => $s['skip_reason'] ?? (!empty($s['skipped']) ? 'hours' : null),
        'signal_delay' => $s['signal_delay'] ?? null,
        'outside' => $outside,
        'skipped_result' => !empty($s['skipped']) ? ($s['result'] ?? null) : null,   // what it would have done
        'skipped_mtg' => !empty($s['skipped']) ? ($s['mtg_result'] ?? null) : null,
        'hyp_result' => $s['hyp_result'] ?? null,     // setup closed without a signal: next-candle result
        'hyp_mtg' => $s['hyp_mtg'] ?? null,
        'log' => $s['log'] ?? [],
        'candle_ts' => $formingTs, 'candle_close_ts' => $formingTs + CANDLE_SECONDS,
        'trade_ts' => $s['trade_ts'] ?? null,
        'checks' => $s['checks'] ?? null,
        'last_event' => $s['last_event'] ?? null, 'last_event_ts' => $s['last_event_ts'] ?? null,
        'setup_ts' => $trade['setup_ts'],
        'marks' => $s['marks'] ?? [],
        'dead_ts' => $s['dead_ts'] ?? null,
        'news' => $newsLine, 'tags' => $tags,
    ];
}

if (defined('FFLC_TEST')) return;   // test harness includes the functions only

/* ------------- health check: open in browser with ?check=1 ------------- */
if (PHP_SAPI !== 'cli' && isset($_GET['check'])) {
    header('Content-Type: text/plain; charset=utf-8');
    ini_set('display_errors', '1'); error_reporting(E_ALL);
    $ok = fn($b) => $b ? 'OK  ' : 'FAIL';
    echo "FFLC engine health check\n========================\n";
    echo $ok(version_compare(PHP_VERSION, '7.4', '>=')) . " PHP version " . PHP_VERSION . " (need 7.4+)\n";
    echo "     This file: " . __FILE__ . "\n";
    $ds = first_existing_dir(dataset_dirs());
    echo $ok($ds) . " Candle folder: " . ($ds ?: 'NOT FOUND. Looked in: ' . implode(' | ', dataset_dirs())) . "\n";
    if ($ds) {
        $f = glob($ds . '/*/FX_*-' . date('Y-m-d') . '.csv') ?: [];
        echo "     Today's CSV files: " . count($f) . " (0 is normal on weekends)\n";
    }
    $ad = find_app_data_dir();
    echo $ok($ad && is_writable($ad)) . " App folder: " . ($ad ?: 'NOT FOUND. Looked in: ' . implode(' | ', app_data_dirs())) . ($ad && !is_writable($ad) ? ' (NOT WRITABLE)' : '') . "\n";
    echo $ok(is_file(__DIR__ . '/db.php')) . " db.php next to this file\n";
    if (is_file(__DIR__ . '/db.php')) {
        require_once __DIR__ . '/db.php';
        $dbok = isset($conn) && $conn instanceof mysqli && !$conn->connect_errno;
        echo $ok($dbok) . " Database connection\n";
        echo $ok(!empty($botToken)) . " Telegram \$botToken set in db.php\n";
        if ($dbok) {
            $r = $conn->query("SELECT COUNT(*) c FROM prediction_trade_data");
            echo $ok($r) . " prediction_trade_data rows: " . ($r ? $r->fetch_assoc()['c'] : $conn->error) . "\n";
        }
    }
    $lk = @fopen(__DIR__ . '/price_alert_worker.lock', 'c');
    $free = $lk && flock($lk, LOCK_EX | LOCK_NB);
    echo ($free ? 'OK  ' : 'BUSY') . " Lock: " . ($free ? 'free' : 'another copy is running right now (fine if cron just started it)') . "\n";
    $sf = glob(STATE_DIR . '/state_*.json') ?: [];
    $bf = $ad ? $ad . '/fflc_board.json' : '';
    $last = $bf && is_file($bf) ? filemtime($bf) : 0;
    echo $ok($last && time() - $last < 120) . " Last engine run: " . ($last ? (time() - $last) . ' sec ago' : 'NEVER, so cron is not running this file') . "\n";
    echo "\nServer time now: " . date('Y-m-d H:i:s T') . " (day " . date('N') . ", 6/7 = weekend)\n";
    exit;
}

/* --------------------------- single instance --------------------------- */
$appDataDir = find_app_data_dir();
$lock = fopen(__DIR__ . '/price_alert_worker.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit;

if (!is_dir(STATE_DIR)) @mkdir(STATE_DIR, 0755, true);
if (!file_exists(STATE_DIR . '/.htaccess')) @file_put_contents(STATE_DIR . '/.htaccess', "Require all denied\nDeny from all\n");

require_once __DIR__ . '/db.php';   // provides $conn (mysqli) and $botToken, same as before
if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_errno) { board_error($appDataDir, 'No database connection (check db.php)'); exit; }
$conn->set_charset('utf8mb4');
$botToken = $botToken ?? '';

$datasetDir = first_existing_dir(dataset_dirs());
if (!$datasetDir) { board_error($appDataDir, 'Candle folder dataset/dataset not found'); exit; }

@set_time_limit(LOOP_SECONDS + 20);
$queueFile = STATE_DIR . '/delete_queue.json';
$chatIds = db_chat_ids($conn);
$start = time();

do {
    $now = time();
    $dow = (int)date('N', $now);
    if ($dow >= 6) {                                        // Sat/Sun: market closed
        if ($appDataDir) write_json_atomic($appDataDir . '/fflc_board.json', ['updated_ts' => $now, 'weekend' => true, 'setups' => []]);
        break;
    }

    $stateFile = STATE_DIR . '/state_' . date('Y-m-d', $now) . '.json';
    $state = read_json($stateFile, []);

    $trades = db_trades($conn);
    $prices = db_prices($conn, array_values(array_unique(array_column($trades, 'pair'))));

    $board = [];
    run_check($trades, $prices, $datasetDir, $appDataDir, $state, $now,
        function ($ev, $trade, $title, $plain, $html, $spoken, $sound, $keep) use ($botToken, $chatIds, $queueFile, $appDataDir) {
            send_to_telegram($botToken, $chatIds, $html, $keep, $queueFile);
            send_to_app($appDataDir, $title, $plain, $spoken, $sound);
        }, $board, $meta);
    if ($appDataDir) {
        $g = $meta['guard'] ?? [];
        // keep each day's final board for the rules report
        if (!is_dir($appDataDir . '/fflc_days')) @mkdir($appDataDir . '/fflc_days', 0755, true);
        write_json_atomic($appDataDir . '/fflc_days/board_' . date('Y-m-d', $now) . '.json', ['date' => date('Y-m-d', $now), 'setups' => $board, 'payout' => PAYOUT]);
        write_json_atomic($appDataDir . '/fflc_board.json', [
            'updated_ts' => $now, 'monday' => $dow === 1, 'setups' => $board,
            'guard' => $g + ['limits' => ['first_losses' => DAILY_MAX_FIRST_LOSSES, 'mtg_losses' => DAILY_MAX_MTG_LOSSES,
                                          'cooldown_min' => COOLDOWN_SEC / 60, 'pair_cooldown_min' => PAIR_COOLDOWN_SEC / 60, 'payout' => PAYOUT]],
            'stale_pairs' => $meta['stale_pairs'] ?? [],
            'window' => TRADE_START_HM . '–' . TRADE_END_HM, 'in_window' => in_trade_window($now),
        ]);
    }

    write_json_atomic($stateFile, $state);
    process_delete_queue($botToken, $queueFile);

    if (time() - $start + CHECK_EVERY_SECONDS > LOOP_SECONDS) break;
    sleep(CHECK_EVERY_SECONDS);
} while (true);

// tidy old state files (keep 7 days)
foreach (glob(STATE_DIR . '/state_*.json') ?: [] as $f) {
    if (filemtime($f) < time() - 7 * 86400) @unlink($f);
}
$conn->close();
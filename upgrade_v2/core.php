<?php
// =============================================================================
// UPGRADE V2 — CORE LOGIC (pure functions, no DB / no network)
//
//   validate_setup()      MD Stage 2  (4 validation rules)
//   calculate_target()    MD Stage 3  (weak / strong pullback target)
//   evaluate_trade()      win / loss / setup_not_formed / pending
//
// Candle formats
//   setup candle : ['O'=>, 'H'=>, 'L'=>, 'C'=>]      (index 0..4 = C1..C5)
//   csv candle   : ['time'=>, 'open'=>, 'high'=>, 'low'=>, 'close'=>]
// =============================================================================

const EPS = 1e-9;
const MIN_CANDLES_TO_BREAK = 6;   // signal candle .. break candle (inclusive) must span at least this many candles

function candle_color(array $c): ?string
{
    $d = (float)$c['C'] - (float)$c['O'];
    if (abs($d) < EPS) return null;           // doji
    return $d > 0 ? 'G' : 'R';
}

// -----------------------------------------------------------------------------
// STAGE 2 — VALIDATION
// Returns ['ok'=>bool, 'reason'=>string, 'direction'=>'UP'|'DOWN'|null]
// direction = colour of C1..C3 (UP = green trend, DOWN = red trend)
// -----------------------------------------------------------------------------
function validate_setup(array $c): array
{
    $fail = fn(string $r) => ['ok' => false, 'reason' => $r, 'direction' => null];

    if (count($c) !== 5) return $fail('need exactly 5 candles');

    // Rule 1 — no doji in any of the 5 candles
    $col = [];
    for ($i = 0; $i < 5; $i++) {
        $col[$i] = candle_color($c[$i]);
        if ($col[$i] === null) return $fail('rule1: doji in C' . ($i + 1));
    }

    // Rule 2 — C1, C2, C3 same colour
    if ($col[0] !== $col[1] || $col[1] !== $col[2]) return $fail('rule2: C1-C3 not same colour');
    $trend     = $col[0];
    $opposite  = $trend === 'G' ? 'R' : 'G';
    $direction = $trend === 'G' ? 'UP' : 'DOWN';

    // Rule 3 — C4 must be opposite (CSV guarantee, still verified); C5 may join; 1..2 total
    if ($col[3] !== $opposite) return $fail('rule3: C4 is not an opposite candle');
    $oppIdx = [3];
    if ($col[4] === $opposite) $oppIdx[] = 4;

    // Rule 4 — opposite candles must NOT touch C3's open (touch or cross = reject)
    $c3Open = (float)$c[2]['O'];
    foreach ($oppIdx as $k) {
        if ($direction === 'UP'   && (float)$c[$k]['L'] <= $c3Open + EPS) return $fail('rule4: pullback low touches C3 open');
        if ($direction === 'DOWN' && (float)$c[$k]['H'] >= $c3Open - EPS) return $fail('rule4: pullback high touches C3 open');
    }

    return ['ok' => true, 'reason' => 'ok', 'direction' => $direction, 'opp' => $oppIdx];
}

// -----------------------------------------------------------------------------
// STAGE 3 — PRICE TARGET (MD logic)
// $c must already be valid. Returns ['target'=>float, 'case'=>string] or null.
// -----------------------------------------------------------------------------
function calculate_target(array $c): ?array
{
    $v = validate_setup($c);
    if (!$v['ok']) return null;

    $dir = $v['direction'];
    $c2 = $c[1];
    $c3 = $c[2];
    $half = ((float)$c3['H'] - (float)$c3['L']) / 2.0;
    $c3mid = (float)$c3['L'] + $half;
    $avg  = 0.0;
    for ($i = 0; $i < 3; $i++) $avg += (float)$c[$i]['H'] - (float)$c[$i]['L'];
    $avg /= 3.0;
    $wickLimit = $avg * 0.15;

    if ($dir === 'DOWN') {                       // red trend, green pullback -> target ABOVE
        $mid  = (float)$c3['L'] + $half;
        $high = max(array_map(fn($k) => (float)$c[$k]['H'], $v['opp']));
        if ($high < $mid) return ['target' => $high, 'case' => 'DOWN-weak', 'mid' => $c3mid];

        $wick = (float)$c3['H'] - max((float)$c3['O'], (float)$c3['C']);
        if ($wick > $wickLimit)                      return ['target' => (float)$c3['H'], 'case' => 'DOWN-2a-c3-wick', 'mid' => $c3mid];
        if ((float)$c3['H'] >= (float)$c2['H'])      return ['target' => (float)$c3['H'], 'case' => 'DOWN-2b-c3-high', 'mid' => $c3mid];
        return ['target' => (float)$c2['H'], 'case' => 'DOWN-2c-c2-high', 'mid' => $c3mid];
    }

    // UP: green trend, red pullback -> target BELOW
    $mid = (float)$c3['H'] - $half;
    $low = min(array_map(fn($k) => (float)$c[$k]['L'], $v['opp']));
    if ($low > $mid) return ['target' => $low, 'case' => 'UP-weak', 'mid' => $c3mid];

    $wick = min((float)$c3['O'], (float)$c3['C']) - (float)$c3['L'];
    if ($wick > $wickLimit)                      return ['target' => (float)$c3['L'], 'case' => 'UP-2a-c3-wick', 'mid' => $c3mid];
    if ((float)$c3['L'] <= (float)$c2['L'])      return ['target' => (float)$c3['L'], 'case' => 'UP-2b-c3-low', 'mid' => $c3mid];
    return ['target' => (float)$c2['L'], 'case' => 'UP-2c-c2-low', 'mid' => $c3mid];
}

// -----------------------------------------------------------------------------
// EVALUATION
//
// $candles        sorted csv candles of the IST day (time = candle open, unix)
// $direction      'UP' or 'DOWN' (colour of C1..C3)
//                 UP   -> target is BELOW; a candle closing below it is the break,
//                         streak colour = red, win = green candle after streak
//                 DOWN -> mirror
// $news           [['impact'=>1|2|3, 'time'=>unix], ...]  (that day)
// $sessionEnd     unix of 21:30 IST, same day. Streak candles and trade
//                 candles must all open at or before it.
// $dayComplete    true  = no more data will ever arrive (history)
//                 false = live day; unresolved cases stay 'pending'
//
// Rules (see README):
//  * break = close beyond target. Streak = consecutive opposite-colour
//    candles (incl. break candle). Need >= 3, then next candle is the trade:
//        1st candle in trade direction -> Direct Win
//        else 2nd candle               -> MTG1 Win
//        else                          -> loss
//  * Break fewer than 6 candles after the signal (signal candle included) -> setup_not_formed at once
//    (unless the break candle carries impact>=2 news, as in the old evaluator).
//  * Otherwise break with streak < 3 -> keep waiting. Streak interrupted after the break
//    (and not in cooldown) before reaching 3 -> setup_not_formed.
//  * News on a candle (from the alert candle on): impact1 = just wait for that candle to complete
//    (no cooldown, streak keeps counting); impact2: 5 candles, impact3: 8 candles cooldown that zeroes the streak.
//    Same exceptions as the old evaluator (see news_cooldown_end()).
//  * News on the TRADE candle also blocks the trade (cooldown applies).
//  * Never broken, or broken but no valid 3-streak by session end -> setup_not_formed.
//  * STRICT (matches price_track_send_alerts.php): any candle of the WIN colour that closes beyond the
//    level before the trade is confirmed -> setup_not_formed at once, even inside a news cooldown.
// -----------------------------------------------------------------------------
function news_impact_for_candle(array $candle, array $news): int
{
    $imp = 0;
    foreach ($news as $n) {
        if ($n['time'] >= $candle['time'] && $n['time'] < $candle['time'] + 300) {
            $imp = max($imp, (int)$n['impact']);
        }
    }
    return $imp;
}

// Returns the new cooldownEndIndex candidate for candle $i or -1 if no cooldown applies.
// Measured cooldown length carried by the news items on this candle ('cd' key), or null when none carries one
// (then the fixed 1/2/3-star rule applies). Only news_calm_lab.php sets 'cd'; live and backfill never do.
function news_len_for_candle(array $candle, array $news): ?int
{
    $len = null;
    foreach ($news as $n) {
        if (!isset($n['cd']) || (int)$n['impact'] <= 0) continue;
        if ($n['time'] >= $candle['time'] && $n['time'] < $candle['time'] + 300) $len = max($len ?? 0, (int)$n['cd']);
    }
    return $len;
}

function news_cooldown_end(int $impact, int $i, bool $touched50Before, bool $brokeThisCandle, ?int $len = null): int
{
    if ($impact <= 0) return -1;
    // $len = measured cooldown for this news on this pair (news_calm_lab.php: candles until the candle size is
    // back to <= 1.3x normal). null = the fixed rule below. A measured length of 1 ("calm on the next candle")
    // behaves exactly like the 1-star rule: just wait for the news candle, no streak reset.
    if ($len !== null) {
        if ($len <= 1) return -1;
    } else {
        // 1-star news: "JUST WAIT FOR THAT NEWS CANDLE TO COMPLETE" (strategy deck, slides 11 + 23).
        // It never resets the streak and never hides an interruption; it only stops an entry ON the news
        // candle (handled at the trade-candle check). Old code made it a 1-candle cooldown that zeroed the
        // streak (GBPCHF 2026-07-02 13:10 #45016) and masked a reversal (CADJPY 2026-07-06 19:40 #45035).
        if ($impact === 1) return -1;
        $len = $impact === 2 ? 5 : 8;
    }
    if (!$touched50Before) return $i + $len;
    return $brokeThisCandle ? -1 : $i + $len;     // news candle that itself breaks the level is allowed
}

function evaluate_trade(
    array $candles, string $direction, float $target,
    int $alertTime, int $sessionEnd, array $news = [], bool $dayComplete = true, ?float $c3Mid = null
): array {
    $n = count($candles);
    $alertIdx = -1;
    for ($i = 0; $i < $n; $i++) {
        if ($candles[$i]['time'] === $alertTime) { $alertIdx = $i; break; }
    }
    if ($alertIdx === -1) return ['result' => 'pending', 'reason' => 'alert candle not in data'];

    $isUp      = $direction === 'UP';
    $streakCol = $isUp ? 'R' : 'G';            // colour that breaks the level
    $winCol    = $isUp ? 'G' : 'R';            // colour of the reversal trade

    $entry    = $candles[$alertIdx]['close'];
    // the "50% level" is the midpoint of C3's range (touch counted from C4 on); fallback only for tests
    $fifty    = $c3Mid ?? ($entry + ($target - $entry) / 2.0);
    $touchFrom = $c3Mid !== null ? $alertIdx - 1 : $alertIdx;
    $touched  = false;
    $streak   = 0;
    $cdEnd    = -1;
    $broken   = false;

    $col = fn(array $c) => candle_color(['O' => $c['open'], 'C' => $c['close']]);
    $broke = fn(array $c) => $isUp ? $c['close'] < $target : $c['close'] > $target;
    $unresolved = fn(string $why) => $dayComplete
        ? ['result' => 'setup_not_formed', 'reason' => $why]
        : ['result' => 'pending', 'reason' => $why];

    for ($i = 0; $i < $n; $i++) {
        $c = $candles[$i];
        $touchedBefore = $touched;

        if ($i >= $touchFrom && !$touched) {
            if ($isUp ? $c['low'] <= $fifty : $c['high'] >= $fifty) $touched = true;
        }

        $impact      = news_impact_for_candle($c, $news);
        $brokeThis   = $broke($c);
        if ($i >= $alertIdx) {
            $cdEnd = max($cdEnd, news_cooldown_end($impact, $i, $touchedBefore, $brokeThis, news_len_for_candle($c, $news)));
        }

        if ($i < $cdEnd) {
            $streak = 0;
        } else {
            $cc = $col($c);
            $streak = ($cc === $streakCol) ? $streak + 1 : 0;
        }

        if ($i < $alertIdx) continue;
        if ($c['time'] > $sessionEnd) break;

        if ($brokeThis && !$broken) {
            // too fast: level already broken fewer than 6 candles after the signal -> dead, don't wait for a streak
            $span = $i - $alertIdx + 1;
            if ($span < MIN_CANDLES_TO_BREAK && $impact < 2) {
                return ['result' => 'setup_not_formed', 'reason' => "level broken too fast: {$span} candle(s) from signal to break (<" . MIN_CANDLES_TO_BREAK . ")", 'result_time' => $c['time']];
            }
        }
        // STRICT (same as the live engine): a candle of the WIN colour closing beyond the level, before a trade is
        // confirmed, consumes the setup - also inside a news cooldown. Without this, a cooldown hid the invalidation
        // and 3 later candles far past the level were counted as a "break" (e.g. EURUSD 2026-06-25 16:30 #44934).
        if ($i > $alertIdx && $brokeThis && $col($c) === $winCol) {
            return ['result' => 'setup_not_formed', 'reason' => 'opposite candle closed beyond the level', 'time' => $c['time']];
        }
        // Once the level has been broken, ANY candle that is not the streak colour (opposite or doji) before the
        // 3-candle streak completes ends the setup - news cooldown or not. A cooldown may delay the trade, it never
        // hides a failed breakout (e.g. EURCHF 2026-07-23 18:05 #45263: green at 18:50 inside a 3-star cooldown).
        if ($i > $alertIdx && $broken && $col($c) !== $streakCol) {
            return ['result' => 'setup_not_formed', 'reason' => 'streak interrupted after break', 'time' => $c['time']];
        }

        if ($brokeThis) {
            $broken = true;
            if ($streak >= 3) {
                // trade candle = $i+1 ; must exist, be inside session and be news-free
                $t1 = $candles[$i + 1] ?? null;
                if ($t1 !== null && $t1['time'] <= $sessionEnd) {
                    $imp1 = news_impact_for_candle($t1, $news);
                    if ($imp1 > 0) {                    // news on the trade candle: always blocks, no exception
                        $cdEnd = max($cdEnd, news_cooldown_end($imp1, $i + 1, false, false, news_len_for_candle($t1, $news)));
                        continue;
                    }
                }
                if ($t1 === null || $t1['time'] > $sessionEnd) {
                    return $unresolved('waiting for trade candle');
                }
                if ($col($t1) === $winCol) {
                    return ['result' => 'win', 'reason' => 'Direct Win', 'time' => $t1['time'], 'price' => $t1['close']];
                }
                $t2 = $candles[$i + 2] ?? null;
                if ($t2 === null || $t2['time'] > $sessionEnd) return $unresolved('waiting for MTG1 candle');
                if ($col($t2) === $winCol) {
                    return ['result' => 'win', 'reason' => 'MTG1 Win', 'time' => $t2['time'], 'price' => $t2['close']];
                }
                return ['result' => 'loss', 'reason' => 'Failed', 'time' => $t2['time'], 'price' => $t2['close']];
            }
        }

        // target already broken, streak dead (and not in cooldown) -> setup invalidated
        if ($broken && $streak === 0 && $i >= $cdEnd) {
            return ['result' => 'setup_not_formed', 'reason' => 'streak interrupted after break', 'time' => $c['time']];
        }
    }

    return $unresolved($broken ? 'break without a valid 3-candle streak' : 'target never broken');
}

<?php
// ============================================================
// HISTORICAL BULK EVALUATOR — v2
//
// Changes from v1:
//   • Signal timestamp: signal_generation_ist (IST) instead of created_at
//   • Target: full 5-branch decision tree instead of flat O3
//   • Signal time gate: 12:30:00–21:30:00 IST (no DB write if outside)
//   • Same-day resolution validation (≤ 21:30 IST, same IST date)
//   • News: event_date + event_time combined, 10-min IST window
//   • Setup validation: C1/C2/C3 must match direction (no doji)
//   • price_target in DB is NEVER overwritten; comparison is logged only
//   • Debug mode (&debug=1): dry-run, verbose per-trade metadata, no DB writes
//
// Direction convention (DB → spec):
//   'UP'   = SELL setup: C1/C2/C3 bullish, C4/C5 bearish pullback
//            target is BELOW current price; evaluator waits for close < target
//   'DOWN' = BUY  setup: C1/C2/C3 bearish, C4/C5 bullish pullback
//            target is ABOVE current price; evaluator waits for close > target
//
// Place at: public_html/dataset/evaluate_historical.php
// Run:      ?start_date=2020-01-01&end_date=2025-06-30&batch=500
// Resume:   &after_id=LAST_PRINTED_ID
// Debug:    &debug=1   (dry-run, full metadata per trade)
// Force:    &force=1   (re-evaluate already-evaluated records)
// ============================================================

ini_set('display_errors', 1);
error_reporting(E_ALL);
set_time_limit(0);
ini_set('memory_limit', '512M');
date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/../db.php';

$IST = new DateTimeZone('Asia/Kolkata');
$UTC = new DateTimeZone('UTC');

// Always initialize this before ANY report/evaluation path.
// Prevents undefined-variable notices when a request takes a path
// that executes before the bulk news-loading section.
$newsEvents = [];

// -------------------------------------------------------
// CONFIG
// -------------------------------------------------------
$startDate  = $_GET['start_date'] ?? '2020-01-01';
$endDate    = $_GET['end_date']   ?? '2025-06-30';
$batchSize  = (int)($_GET['batch']    ?? 500);
$afterId    = (int)($_GET['after_id'] ?? 0);
$forceReval = isset($_GET['force']) && $_GET['force'] === '1';
$debugMode  = isset($_GET['debug']) && $_GET['debug'] === '1';

// IST session window, in seconds-from-midnight
// 12:30:00 = 45000 s, 21:30:00 = 77400 s — both endpoints INCLUSIVE
define('SESSION_START_SECS', 45000);
define('SESSION_END_SECS',   77400);

// -------------------------------------------------------
// HELPER: seconds-from-midnight in IST, from any DateTime
// -------------------------------------------------------
function istSecondsOfDay(DateTime $dt): int
{
    $ist = clone $dt;
    $ist->setTimezone(new DateTimeZone('Asia/Kolkata'));
    return (int)$ist->format('H') * 3600
         + (int)$ist->format('i') * 60
         + (int)$ist->format('s');
}

// -------------------------------------------------------
// CSV PATH ROUTER — UNCHANGED from original
// signal_generation_ist is stored as IST (YYYY-MM-DD HH:MM:SS)
// -------------------------------------------------------
function getHistoricalCsvPath(string $pair, string $lastAlertTimeIST): string
{
    $date = substr($lastAlertTimeIST, 0, 10);
    $ts   = strtotime($lastAlertTimeIST); // server TZ = Asia/Kolkata, safe

    if ($ts < strtotime('2025-06-01 00:00:00')) {
        return __DIR__ . "/BEFORE-JUN-2025/{$pair}/FX_{$pair}-{$date}.csv";
    } elseif ($ts < strtotime('2026-03-01 00:00:00')) {
        return __DIR__ . "/dataset/JUN-2025 TO FEB-2026/FX_{$pair}.csv";
    } else {
        return __DIR__ . "/dataset/dataset/FX_{$pair}.csv";
    }
}

// -------------------------------------------------------
// CSV READER — UNCHANGED from original
// Loads candles within [alertTimestamp-3600, sessionEnd+600]
// -------------------------------------------------------
function fetchHistoricalCandles(string $filePath, int $alertTimestamp, int $sessionEndTimestamp): array
{
    $out = [];
    if (!file_exists($filePath)) return $out;

    $handle = fopen($filePath, 'r');
    if (!$handle) return $out;

    fgets($handle); // skip header

    $threshold   = $alertTimestamp - 3600;
    $hardCeiling = $sessionEndTimestamp + 600; // 2 candles past session end

    while (($line = fgets($handle)) !== false) {
        $d = str_getcsv(trim($line));
        if (count($d) < 5 || !is_numeric($d[0])) continue;
        $t = (int)$d[0];
        if ($t < $threshold)   continue;
        if ($t > $hardCeiling) break;
        $out[] = [
            'time'  => $t,
            'open'  => (float)$d[1],
            'high'  => (float)$d[2],
            'low'   => (float)$d[3],
            'close' => (float)$d[4],
        ];
    }
    fclose($handle);
    return $out;
}

// -------------------------------------------------------
// EVALUATOR — UNCHANGED (verbatim from original)
// Receives the RECALCULATED target, never the DB-stored one.
// -------------------------------------------------------
function evaluatePatternTrade($candles, $direction, $targetPrice, $alertTimestamp, $sessionEndTimestamp, $newsEvents = [])
{
    $alertCandleIndex = -1;
    for ($i = 0; $i < count($candles); $i++) {
        if ($alertTimestamp >= $candles[$i]['time'] && $alertTimestamp < ($candles[$i]['time'] + 300)) {
            $alertCandleIndex = $i;
            break;
        }
    }
    if ($alertCandleIndex === -1) {
        return ['result' => 'pending', 'reason' => 'Waiting for CSV candle data matching alert time.'];
    }

    $entryPrice        = $candles[$alertCandleIndex]['close'];
    $fiftyPercentPrice = $entryPrice + (($targetPrice - $entryPrice) / 2);
    $touched50Percent  = false;

    $consecutiveRed   = 0;
    $consecutiveGreen = 0;

    $startWaveIndex = $alertCandleIndex;
    for ($j = $alertCandleIndex; $j < count($candles); $j++) {
        $cTemp = $candles[$j];
        if ($direction === 'UP') {
            if ($cTemp['close'] < $cTemp['open']) { $startWaveIndex = $j; break; }
        } elseif ($direction === 'DOWN') {
            if ($cTemp['close'] > $cTemp['open']) { $startWaveIndex = $j; break; }
        }
    }

    $targetBroken     = false;
    $cooldownEndIndex = -1;

    for ($i = 0; $i < count($candles); $i++) {
        $c = $candles[$i];

        $was50PercentTouchedBeforeThisCandle = $touched50Percent;

        if ($i >= $alertCandleIndex && !$touched50Percent) {
            if ($direction === 'UP'   && $c['low']  <= $fiftyPercentPrice) $touched50Percent = true;
            elseif ($direction === 'DOWN' && $c['high'] >= $fiftyPercentPrice) $touched50Percent = true;
        }

        $impactForCandle = 0;
        foreach ($newsEvents as $news) {
            if ($news['time'] >= $c['time'] && $news['time'] < ($c['time'] + 300)) {
                $impactForCandle = max($impactForCandle, (int)$news['impact']);
            }
        }

        $brokeTargetThisCandle = false;
        if ($direction === 'UP'   && $c['close'] < $targetPrice) $brokeTargetThisCandle = true;
        elseif ($direction === 'DOWN' && $c['close'] > $targetPrice) $brokeTargetThisCandle = true;

        if ($impactForCandle > 0 && $i >= $alertCandleIndex) {
            if ($impactForCandle == 1) {
                $cooldownEndIndex = max($cooldownEndIndex, $i + 1);
            } else {
                if (!$was50PercentTouchedBeforeThisCandle) {
                    $cooldownEndIndex = max($cooldownEndIndex, $i + ($impactForCandle == 2 ? 5 : 8));
                } else {
                    if (!$brokeTargetThisCandle) {
                        $cooldownEndIndex = max($cooldownEndIndex, $i + ($impactForCandle == 2 ? 5 : 8));
                    }
                }
            }
        }

        if ($i < $cooldownEndIndex) {
            $consecutiveRed = 0; $consecutiveGreen = 0;
        } else {
            if      ($c['close'] < $c['open']) { $consecutiveRed++;   $consecutiveGreen = 0; }
            elseif  ($c['close'] > $c['open']) { $consecutiveGreen++; $consecutiveRed   = 0; }
            else                               { $consecutiveRed = 0; $consecutiveGreen = 0; }
        }

        if ($i >= $alertCandleIndex) {
            if ($c['time'] > $sessionEndTimestamp) break;

            $waveLength = ($i >= $startWaveIndex)
                ? $i - $startWaveIndex + 1
                : $i - $alertCandleIndex + 1;

            if ($direction === 'UP') {
                if ($c['close'] < $targetPrice) {
                    if (!$targetBroken) {
                        $isNewsBreak = ($impactForCandle >= 2);
                        if ($waveLength < 3 && !$isNewsBreak)
                            return ['result' => 'setup_not_formed', 'reason' => 'Too fast.'];
                        $targetBroken = true;
                    }
                    if ($consecutiveRed >= 3) {
                        $c1 = $candles[$i + 1] ?? null;
                        $c2 = $candles[$i + 2] ?? null;
                        if (!$c1) return ['result' => 'pending', 'reason' => 'Waiting for C1.'];
                        if ($c1['close'] > $c1['open'])
                            return ['result' => 'win', 'reason' => 'Direct Win.', 'time' => $c1['time'], 'price' => $c1['close']];
                        if (!$c2) return ['result' => 'pending', 'reason' => 'Waiting for C2.'];
                        if ($c2['close'] > $c2['open'])
                            return ['result' => 'win', 'reason' => 'MTG1 Win.', 'time' => $c2['time'], 'price' => $c2['close']];
                        return ['result' => 'loss', 'reason' => 'Failed.', 'time' => $c2['time'], 'price' => $c2['close']];
                    }
                }
                if ($targetBroken && $consecutiveRed === 0 && $i >= $cooldownEndIndex)
                    return ['result' => 'setup_not_formed', 'reason' => 'Invalid streak.'];
            }

            if ($direction === 'DOWN') {
                if ($c['close'] > $targetPrice) {
                    if (!$targetBroken) {
                        $isNewsBreak = ($impactForCandle >= 2);
                        if ($waveLength < 3 && !$isNewsBreak)
                            return ['result' => 'setup_not_formed', 'reason' => 'Too fast.'];
                        $targetBroken = true;
                    }
                    if ($consecutiveGreen >= 3) {
                        $c1 = $candles[$i + 1] ?? null;
                        $c2 = $candles[$i + 2] ?? null;
                        if (!$c1) return ['result' => 'pending', 'reason' => 'Waiting for C1.'];
                        if ($c1['close'] < $c1['open'])
                            return ['result' => 'win', 'reason' => 'Direct Win.', 'time' => $c1['time'], 'price' => $c1['close']];
                        if (!$c2) return ['result' => 'pending', 'reason' => 'Waiting for C2.'];
                        if ($c2['close'] < $c2['open'])
                            return ['result' => 'win', 'reason' => 'MTG1 Win.', 'time' => $c2['time'], 'price' => $c2['close']];
                        return ['result' => 'loss', 'reason' => 'Failed.', 'time' => $c2['time'], 'price' => $c2['close']];
                    }
                }
                if ($targetBroken && $consecutiveGreen === 0 && $i >= $cooldownEndIndex)
                    return ['result' => 'setup_not_formed', 'reason' => 'Invalid streak.'];
            }
        }
    }

    if ($targetBroken) {
        $lastCandle = end($candles);
        return ($lastCandle && $lastCandle['time'] >= $sessionEndTimestamp)
            ? ['result' => 'setup_not_formed', 'reason' => 'Invalid streak.']
            : ['result' => 'pending',           'reason' => 'Waiting for setup streak.'];
    }

    return ['result' => 'pending', 'reason' => 'Target not broken.'];
}

// -------------------------------------------------------
// TARGET CALCULATOR — NEW
//
// Implements the full spec decision tree.
//
// Parameters
//   $setupCandles  : 5-element array, index 0=C1 (oldest) … 4=C5 (newest alert)
//                    Each element: ['O'=>float, 'H'=>float, 'L'=>float, 'C'=>float]
//                    Sourced from raw_trade_data.O1/H1/L1/C1 … O5/H5/L5/C5
//
//   $direction     : 'UP'  → SELL spec (C1/C2/C3 bullish, C4/C5 bearish pullback)
//                            target is BELOW current price
//                    'DOWN'→ BUY  spec (C1/C2/C3 bearish, C4/C5 bullish pullback)
//                            target is ABOVE current price
//
//   $signalTimestamp : unix timestamp derived from signal_generation_ist (IST string → getTimestamp())
//
//   $newsEvents    : array of ['impact'=>int, 'time'=>int(unix)]
//                    event_date+event_time combined and stored as IST unix timestamps
//
// Returns
//   metadata array (always); check ['valid'] before using ['final_target']
//
//   Possible target_reason values:
//     STRONG_PULLBACK_C3_MIDPOINT
//     WEAK_PULLBACK_C1_OPEN
//     WEAK_PULLBACK_NEWS_PROMINENT_C3_WICK
//     WEAK_PULLBACK_NEWS_NONPROMINENT_C2_C3_EXTREME
//     SKIPPED_INSUFFICIENT_CANDLES
//     SKIPPED_INVALID_C1C2C3_FOR_SELL
//     SKIPPED_INVALID_C1C2C3_FOR_BUY
//     SKIPPED_UNKNOWN_DIRECTION
// -------------------------------------------------------
function calculateTarget(
    array  $setupCandles,
    string $direction,
    int    $signalTimestamp,
    array  $newsEvents = []
): array {
    $meta = [
        'valid'             => false,
        'direction'         => $direction,
        'pullback_strength' => null,
        'c3_midpoint'       => null,
        'standard_target'   => null,
        'final_target'      => null,
        'news_found'        => false,
        'news_impact'       => 0,
        'news_time_ist'     => null,
        'avg_size'          => null,
        'wick_size'         => null,
        'wick_prominent'    => false,
        'target_reason'     => 'SKIPPED_UNKNOWN',
    ];

    if (count($setupCandles) < 5) {
        $meta['target_reason'] = 'SKIPPED_INSUFFICIENT_CANDLES';
        return $meta;
    }

    [$c1, $c2, $c3, $c4, $c5] = $setupCandles;

    // ----------------------------------------------------------------
    // Validate C1/C2/C3 direction — doji candles (open == close) fail.
    // Strict inequality only: no epsilon, matching the spec's "strictly".
    // ----------------------------------------------------------------
    if ($direction === 'UP') {
        // SELL setup: C1, C2, C3 must all be bullish (close > open)
        if (!($c1['C'] > $c1['O'] && $c2['C'] > $c2['O'] && $c3['C'] > $c3['O'])) {
            $meta['target_reason'] = 'SKIPPED_INVALID_C1C2C3_FOR_SELL';
            return $meta;
        }
    } elseif ($direction === 'DOWN') {
        // BUY setup: C1, C2, C3 must all be bearish (close < open)
        if (!($c1['C'] < $c1['O'] && $c2['C'] < $c2['O'] && $c3['C'] < $c3['O'])) {
            $meta['target_reason'] = 'SKIPPED_INVALID_C1C2C3_FOR_BUY';
            return $meta;
        }
    } else {
        $meta['target_reason'] = 'SKIPPED_UNKNOWN_DIRECTION';
        return $meta;
    }

    $meta['valid'] = true;

    // ----------------------------------------------------------------
    // C3 midpoint — formula identical for both directions per spec §3
    // SELL: C3_Low + ((C3_High - C3_Low) / 2)  = (C3_H + C3_L) / 2
    // BUY : C3_High - ((C3_High - C3_Low) / 2) = (C3_H + C3_L) / 2
    // ----------------------------------------------------------------
    $c3Midpoint          = ($c3['H'] + $c3['L']) / 2.0;
    $meta['c3_midpoint'] = $c3Midpoint;

    // ----------------------------------------------------------------
    // Pullback strength check (§4)
    // SELL/UP  : STRONG if any of C4, C5 HIGH >= C3 midpoint (inclusive)
    // BUY /DOWN: STRONG if any of C4, C5 LOW  <= C3 midpoint (inclusive)
    // ----------------------------------------------------------------
    if ($direction === 'UP') {
        $strong = ($c4['H'] >= $c3Midpoint || $c5['H'] >= $c3Midpoint);
    } else {
        $strong = ($c4['L'] <= $c3Midpoint || $c5['L'] <= $c3Midpoint);
    }

    $meta['pullback_strength'] = $strong ? 'STRONG' : 'WEAK';

    // ----------------------------------------------------------------
    // STRONG branch (§5): target = C3 midpoint, no news check
    // ----------------------------------------------------------------
    if ($strong) {
        $meta['standard_target'] = $c3Midpoint;
        $meta['final_target']    = $c3Midpoint;
        $meta['target_reason']   = 'STRONG_PULLBACK_C3_MIDPOINT';
        return $meta;
    }

    // ----------------------------------------------------------------
    // WEAK branch (§5): default target = C1 open
    // ----------------------------------------------------------------
    $meta['standard_target'] = $c1['O'];

    // ----------------------------------------------------------------
    // News check (§6, §7): Impact ≥ 2 event within next 10 IST minutes.
    // "Next 10 minutes" = [signalTimestamp, signalTimestamp + 600).
    // Comparison is between unix timestamps — timezone-independent.
    // Impact 1 does NOT qualify; Impact 2 or 3 does.
    // ----------------------------------------------------------------
    $newsWindowEnd  = $signalTimestamp + 600;
    $qualifyingNews = null;

    foreach ($newsEvents as $news) {
        if ((int)$news['impact'] >= 2
            && $news['time'] >= $signalTimestamp
            && $news['time'] <  $newsWindowEnd
        ) {
            // Keep the earliest qualifying event for logging
            if ($qualifyingNews === null || $news['time'] < $qualifyingNews['time']) {
                $qualifyingNews = $news;
            }
        }
    }

    if ($qualifyingNews === null) {
        // No qualifying news — keep C1 open
        $meta['final_target']  = $c1['O'];
        $meta['target_reason'] = 'WEAK_PULLBACK_C1_OPEN';
        return $meta;
    }

    // News found — record metadata
    $newsDt = (new DateTime('@' . $qualifyingNews['time']))
                ->setTimezone(new DateTimeZone('Asia/Kolkata'));
    $meta['news_found']    = true;
    $meta['news_impact']   = (int)$qualifyingNews['impact'];
    $meta['news_time_ist'] = $newsDt->format('Y-m-d H:i:s');

    // ----------------------------------------------------------------
    // Average candle size (§8): full HIGH-LOW range of C1, C2, C3
    // ----------------------------------------------------------------
    $avgSize          = (($c1['H'] - $c1['L']) + ($c2['H'] - $c2['L']) + ($c3['H'] - $c3['L'])) / 3.0;
    $meta['avg_size'] = $avgSize;

    if ($direction === 'UP') {
        // ----------------------------------------------------------------
        // SELL wick override (§9)
        // Upper wick = C3_High − max(C3_Open, C3_Close)
        // Prominent   = Upper_Wick  >  Avg_Size * 0.15  (strictly greater)
        // Prominent   → target = C3_High
        // Not prom.   → target = max(C2_High, C3_High)
        // ----------------------------------------------------------------
        $upperWick              = $c3['H'] - max($c3['O'], $c3['C']);
        $meta['wick_size']      = $upperWick;
        $prominent              = $upperWick > ($avgSize * 0.15);  // strictly >
        $meta['wick_prominent'] = $prominent;

        if ($prominent) {
            $meta['final_target']  = $c3['H'];
            $meta['target_reason'] = 'WEAK_PULLBACK_NEWS_PROMINENT_C3_WICK';
        } else {
            $meta['final_target']  = max($c2['H'], $c3['H']);
            $meta['target_reason'] = 'WEAK_PULLBACK_NEWS_NONPROMINENT_C2_C3_EXTREME';
        }
    } else {
        // ----------------------------------------------------------------
        // BUY wick override (§10)
        // Lower wick = min(C3_Open, C3_Close) − C3_Low
        // Prominent   = Lower_Wick  >  Avg_Size * 0.15  (strictly greater)
        // Prominent   → target = C3_Low
        // Not prom.   → target = min(C2_Low, C3_Low)
        // ----------------------------------------------------------------
        $lowerWick              = min($c3['O'], $c3['C']) - $c3['L'];
        $meta['wick_size']      = $lowerWick;
        $prominent              = $lowerWick > ($avgSize * 0.15);  // strictly >
        $meta['wick_prominent'] = $prominent;

        if ($prominent) {
            $meta['final_target']  = $c3['L'];
            $meta['target_reason'] = 'WEAK_PULLBACK_NEWS_PROMINENT_C3_WICK';
        } else {
            $meta['final_target']  = min($c2['L'], $c3['L']);
            $meta['target_reason'] = 'WEAK_PULLBACK_NEWS_NONPROMINENT_C2_C3_EXTREME';
        }
    }

    return $meta;
}


// -------------------------------------------------------
// VISUAL VERIFICATION — plot one historical setup
// Open with ?plot_id=RAW_TRADE_ID
// No database writes.
// -------------------------------------------------------
if (isset($_GET['plot_id']) && ctype_digit((string)$_GET['plot_id'])) {
    $plotId = (int)$_GET['plot_id'];

    $stmt = $conn->prepare("
        SELECT p.raw_trade_id, p.pair_name, p.price_target AS stored_target,
               p.trade_direction, p.signal_generation_ist,
               r.O1,r.H1,r.L1,r.C1,
               r.O2,r.H2,r.L2,r.C2,
               r.O3,r.H3,r.L3,r.C3,
               r.O4,r.H4,r.L4,r.C4,
               r.O5,r.H5,r.L5,r.C5
        FROM prediction_trade_data p
        INNER JOIN raw_trade_data r ON p.raw_trade_id = r.id
        WHERE p.raw_trade_id = ?
        LIMIT 1
    ");
    $stmt->bind_param('i', $plotId);
    $stmt->execute();
    $plotTrade = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$plotTrade) {
        http_response_code(404);
        echo '<h2>Trade not found</h2>';
        exit;
    }

    $plotPair       = $plotTrade['pair_name'];
    $plotDirection  = $plotTrade['trade_direction'];
    $plotAlertIST   = $plotTrade['signal_generation_ist'];
    $plotSignalDt   = new DateTime($plotAlertIST, $IST);
    $plotSignalTs   = $plotSignalDt->getTimestamp();
    $plotDateIST    = $plotSignalDt->format('Y-m-d');
    $plotSessionEnd = new DateTime($plotDateIST . ' 21:30:00', $IST);
    $plotSessionEndTs = $plotSessionEnd->getTimestamp();

    $plotSetup = [
        ['O'=>(float)$plotTrade['O1'],'H'=>(float)$plotTrade['H1'],'L'=>(float)$plotTrade['L1'],'C'=>(float)$plotTrade['C1']],
        ['O'=>(float)$plotTrade['O2'],'H'=>(float)$plotTrade['H2'],'L'=>(float)$plotTrade['L2'],'C'=>(float)$plotTrade['C2']],
        ['O'=>(float)$plotTrade['O3'],'H'=>(float)$plotTrade['H3'],'L'=>(float)$plotTrade['L3'],'C'=>(float)$plotTrade['C3']],
        ['O'=>(float)$plotTrade['O4'],'H'=>(float)$plotTrade['H4'],'L'=>(float)$plotTrade['L4'],'C'=>(float)$plotTrade['C4']],
        ['O'=>(float)$plotTrade['O5'],'H'=>(float)$plotTrade['H5'],'L'=>(float)$plotTrade['L5'],'C'=>(float)$plotTrade['C5']],
    ];

    // Load news for this IST date. News timestamps are converted to Unix
    // from their IST date/time, just like the bulk evaluator.
    $plotNews = [];
    $safeDate = $conn->real_escape_string($plotDateIST);
    $nr = $conn->query("
        SELECT impact,event_date,event_time
        FROM economic_events
        WHERE event_date = '{$safeDate}'
    ");
    if ($nr) {
        while ($n = $nr->fetch_assoc()) {
            $raw = trim($n['event_time']);
            $tsText = (strlen($raw) <= 8) ? $n['event_date'].' '.$raw : $raw;
            try {
                $nd = new DateTime($tsText, $IST);
                $plotNews[] = ['impact'=>(int)$n['impact'], 'time'=>$nd->getTimestamp()];
            } catch (Exception $e) {}
        }
        $nr->free();
    }

    $plotMeta = calculateTarget($plotSetup, $plotDirection, $plotSignalTs, $plotNews);
    $plotTarget = $plotMeta['final_target'];

    $plotCsv = getHistoricalCsvPath($plotPair, $plotAlertIST);
    $plotCandles = fetchHistoricalCandles($plotCsv, $plotSignalTs, $plotSessionEndTs);

    $plotAlertIndex = -1;
    foreach ($plotCandles as $pi => $pc) {
        if ($plotSignalTs >= $pc['time'] && $plotSignalTs < ($pc['time'] + 300)) {
            $plotAlertIndex = $pi;
            break;
        }
    }

    $plotC3Mid = $plotMeta['c3_midpoint'];
    $plotMidTouched = false;
    if ($plotC3Mid !== null) {
        if ($plotDirection === 'UP') {
            $plotMidTouched = ($plotSetup[3]['H'] >= $plotC3Mid || $plotSetup[4]['H'] >= $plotC3Mid);
        } else {
            $plotMidTouched = ($plotSetup[3]['L'] <= $plotC3Mid || $plotSetup[4]['L'] <= $plotC3Mid);
        }
    }

    // Checks from the written setup description, shown for manual verification.
    $oppositeOk = false;
    $openNotTouched = false;
    if ($plotDirection === 'UP') {
        $oppositeOk = ($plotSetup[3]['C'] < $plotSetup[3]['O'] && $plotSetup[4]['C'] < $plotSetup[4]['O']);
        $openNotTouched = ($plotSetup[3]['L'] > $plotSetup[2]['O'] && $plotSetup[4]['L'] > $plotSetup[2]['O']);
    } elseif ($plotDirection === 'DOWN') {
        $oppositeOk = ($plotSetup[3]['C'] > $plotSetup[3]['O'] && $plotSetup[4]['C'] > $plotSetup[4]['O']);
        $openNotTouched = ($plotSetup[3]['H'] < $plotSetup[2]['O'] && $plotSetup[4]['H'] < $plotSetup[2]['O']);
    }

    // Is there a fourth same-colour candle immediately before C1?
    $fourthStreak = null;
    if ($plotAlertIndex >= 5) {
        $prev = $plotCandles[$plotAlertIndex - 5];
        if ($plotDirection === 'UP') {
            $fourthStreak = ($prev['close'] > $prev['open']);
        } elseif ($plotDirection === 'DOWN') {
            $fourthStreak = ($prev['close'] < $prev['open']);
        }
    }

    // Evaluate this one record for the plot page.
    $plotEval = null;
    if (!empty($plotCandles) && $plotMeta['valid']) {
        $plotEval = evaluatePatternTrade(
            $plotCandles, $plotDirection, (float)$plotTarget,
            $plotSignalTs, $plotSessionEndTs, $plotNews
        );
    }

    // Convert only for display; calculations remain Unix.
    $plotJsCandles = [];
    foreach ($plotCandles as $pc) {
        $dt = (new DateTime('@'.$pc['time']))->setTimezone($IST);
        $plotJsCandles[] = [
            'time'=>$pc['time'],
            'label'=>$dt->format('H:i'),
            'date'=>$dt->format('Y-m-d H:i'),
            'o'=>$pc['open'],'h'=>$pc['high'],'l'=>$pc['low'],'c'=>$pc['close']
        ];
    }

    $setupIndices = [];
    if ($plotAlertIndex >= 4) {
        $setupIndices = [$plotAlertIndex-4,$plotAlertIndex-3,$plotAlertIndex-2,$plotAlertIndex-1,$plotAlertIndex];
    }

    header('Content-Type: text/html; charset=UTF-8');
    ?>
    <!doctype html>
    <html>
    <head>
      <meta charset="utf-8">
      <title>Setup Plot #<?= htmlspecialchars((string)$plotId) ?></title>
      <style>
        body{font-family:Arial,sans-serif;margin:20px;background:#f6f7f9;color:#111}
        .top{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
        .card{background:#fff;border:1px solid #ddd;border-radius:10px;padding:12px 16px;margin:10px 0}
        .ok{font-weight:700}.bad{font-weight:700}
        .chartWrap{overflow:auto;background:#fff;border:1px solid #ccc;border-radius:10px;padding:10px}
        canvas{display:block}
        button{padding:8px 12px;border:1px solid #999;border-radius:6px;background:#fff;cursor:pointer}
        table{border-collapse:collapse;width:100%;max-width:1100px;background:#fff}
        td,th{padding:7px 9px;border:1px solid #ddd;text-align:left}
        code{background:#eee;padding:2px 4px}
      </style>
    </head>
    <body>
      <div class="top">
        <h2 style="margin:0">Setup Verification — #<?= htmlspecialchars((string)$plotId) ?> <?= htmlspecialchars($plotPair) ?></h2>
        <button onclick="history.back()">← Back</button>
      </div>

      <div class="card">
        <table>
          <tr><th>Signal</th><td><?= htmlspecialchars($plotAlertIST) ?> IST</td></tr>
          <tr><th>Unix signal</th><td><?= (int)$plotSignalTs ?></td></tr>
          <tr><th>Direction</th><td><?= htmlspecialchars($plotDirection) ?></td></tr>
          <tr><th>Stored target</th><td><?= number_format((float)$plotTrade['stored_target'],5) ?></td></tr>
          <tr><th>Recalculated target</th><td><?= $plotTarget === null ? 'N/A' : number_format((float)$plotTarget,5) ?></td></tr>
          <tr><th>C3 50% midpoint</th><td><?= $plotC3Mid === null ? 'N/A' : number_format((float)$plotC3Mid,5) ?></td></tr>
          <tr><th>C4/C5 touched C3 50%</th><td class="<?= $plotMidTouched ? 'bad':'ok' ?>"><?= $plotMidTouched ? 'YES — STRONG' : 'NO — WEAK / 50% NOT TOUCHED' ?></td></tr>
          <tr><th>C4/C5 opposite colour</th><td class="<?= $oppositeOk ? 'ok':'bad' ?>"><?= $oppositeOk ? 'YES':'NO' ?></td></tr>
          <tr><th>C4/C5 touched C3 open</th><td class="<?= $openNotTouched ? 'ok':'bad' ?>"><?= $openNotTouched ? 'NO — valid pullback' : 'YES — pullback rule violated' ?></td></tr>
          <tr><th>4th same-colour candle before C1</th><td><?= $fourthStreak === null ? 'Not available' : ($fourthStreak ? 'YES':'NO') ?></td></tr>
          <tr><th>Target reason</th><td><?= htmlspecialchars((string)$plotMeta['target_reason']) ?></td></tr>
          <tr><th>Evaluator result</th><td><?= $plotEval ? htmlspecialchars(strtoupper($plotEval['result']).' — '.$plotEval['reason']) : 'Not evaluated (invalid setup / no candles)' ?></td></tr>
        </table>
      </div>

      <div class="card">
        <b>Colour legend:</b>
        C1–C5 are highlighted. Dashed horizontal line = C3 50% midpoint.
        Target line = recalculated target. The chart labels are IST.
      </div>

      <div class="chartWrap">
        <canvas id="chart" width="<?= max(1200, count($plotJsCandles)*18) ?>" height="650"></canvas>
      </div>

      <script>
      const candles = <?= json_encode($plotJsCandles, JSON_NUMERIC_CHECK|JSON_UNESCAPED_SLASHES) ?>;
      const setupIndices = <?= json_encode($setupIndices, JSON_NUMERIC_CHECK) ?>;
      const alertIndex = <?= (int)$plotAlertIndex ?>;
      const mid = <?= $plotC3Mid === null ? 'null' : json_encode((float)$plotC3Mid) ?>;
      const target = <?= $plotTarget === null ? 'null' : json_encode((float)$plotTarget) ?>;
      const canvas = document.getElementById('chart');
      const ctx = canvas.getContext('2d');

      if (!candles.length) {
        ctx.font='16px Arial';
        ctx.fillText('No CSV candles found for this setup.',20,40);
      } else {
        const W=canvas.width,H=canvas.height;
        const left=65,right=20,top=25,bottom=70;
        const cw=Math.max(8,Math.min(18,(W-left-right)/candles.length));
        const plotW=cw*candles.length;
        const lows=candles.map(x=>x.l), highs=candles.map(x=>x.h);
        let minP=Math.min(...lows), maxP=Math.max(...highs);
        if(mid!==null){minP=Math.min(minP,mid);maxP=Math.max(maxP,mid);}
        if(target!==null){minP=Math.min(minP,target);maxP=Math.max(maxP,target);}
        const pad=(maxP-minP)*0.08 || 0.001;
        minP-=pad; maxP+=pad;
        const py=p=>top+(maxP-p)/(maxP-minP)*(H-top-bottom);
        const ix=i=>left+i*cw+cw/2;

        ctx.font='11px Arial';
        ctx.strokeStyle='#ddd';
        ctx.fillStyle='#333';

        for(let g=0;g<=8;g++){
          const p=minP+(maxP-minP)*g/8, y=py(p);
          ctx.beginPath();ctx.moveTo(left,y);ctx.lineTo(left+plotW,y);ctx.stroke();
          ctx.fillText(p.toFixed(5),5,y+4);
        }

        candles.forEach((x,i)=>{
          const isSetup=setupIndices.includes(i);
          const bodyTop=py(Math.max(x.o,x.c)), bodyBot=py(Math.min(x.o,x.c));
          const xmid=ix(i);
          const bodyH=Math.max(1,bodyBot-bodyTop);

          ctx.strokeStyle = x.c>=x.o ? '#16823b' : '#b22';
          ctx.beginPath();ctx.moveTo(xmid,py(x.h));ctx.lineTo(xmid,py(x.l));ctx.stroke();

          ctx.fillStyle = x.c>=x.o ? '#8fd19e' : '#e58b8b';
          if(isSetup) ctx.fillStyle = x.c>=x.o ? '#4caf50' : '#e53935';
          ctx.fillRect(xmid-cw*0.32,bodyTop,cw*0.64,bodyH);

          if(i===alertIndex){
            ctx.strokeStyle='#111';ctx.lineWidth=2;
            ctx.strokeRect(xmid-cw*0.45,py(x.h)-4,cw*0.9,py(x.l)-py(x.h)+8);
            ctx.lineWidth=1;
          }

          if(i%5===0 || i===alertIndex){
            ctx.save();ctx.translate(xmid,H-bottom+20);ctx.rotate(-Math.PI/4);
            ctx.fillStyle='#333';ctx.fillText(x.label,0,0);ctx.restore();
          }
        });

        function line(price,label,dash){
          if(price===null)return;
          const y=py(price);
          ctx.save();ctx.strokeStyle='#333';ctx.setLineDash(dash?[6,5]:[]);
          ctx.beginPath();ctx.moveTo(left,y);ctx.lineTo(left+plotW,y);ctx.stroke();
          ctx.setLineDash([]);ctx.fillStyle='#111';ctx.fillText(label+' '+Number(price).toFixed(5),left+5,y-5);ctx.restore();
        }
        line(mid,'C3 50%',true);
        line(target,'TARGET',false);

        ctx.fillStyle='#111';
        ctx.fillText('C1', ix(setupIndices[0])-7, 15);
        ctx.fillText('C2', ix(setupIndices[1])-7, 15);
        ctx.fillText('C3', ix(setupIndices[2])-7, 15);
        ctx.fillText('C4', ix(setupIndices[3])-7, 15);
        ctx.fillText('C5', ix(setupIndices[4])-7, 15);
      }
      </script>
    </body>
    </html>
    <?php
    exit;
}

// -------------------------------------------------------
// SELF-TESTS — run via ?mode=test (no DB required for target logic)
// Tests the calculateTarget() decision tree against known inputs.
// -------------------------------------------------------
if (isset($_GET['mode']) && $_GET['mode'] === 'test') {
    echo '<pre>';
    echo "====================================================\n";
    echo " calculateTarget() SELF-TESTS\n";
    echo "====================================================\n\n";

    $pass = 0; $fail = 0;
    $fakeTs = strtotime('2024-01-10 14:00:00'); // IST timestamp for signal

    // Helper
    $check = function(string $label, $got, $expected) use (&$pass, &$fail) {
        $ok = (abs((float)$got - (float)$expected) < 0.00001);
        echo "  " . ($ok ? "✓" : "✗") . " {$label}\n";
        if (!$ok) echo "       got={$got} expected={$expected}\n";
        $ok ? $pass++ : $fail++;
    };
    $checkStr = function(string $label, $got, $expected) use (&$pass, &$fail) {
        $ok = ($got === $expected);
        echo "  " . ($ok ? "✓" : "✗") . " {$label}\n";
        if (!$ok) echo "       got='{$got}' expected='{$expected}'\n";
        $ok ? $pass++ : $fail++;
    };

    // --- T1: Strong SELL (UP) — C4/C5 high crosses C3 midpoint ---
    echo "T1: Strong SELL (UP) — C4/C5 HIGH >= C3 midpoint → target = C3 midpoint\n";
    $c = [
        ['O'=>1.1000,'H'=>1.1020,'L'=>1.0990,'C'=>1.1015], // C1 bullish
        ['O'=>1.1015,'H'=>1.1035,'L'=>1.1010,'C'=>1.1030], // C2 bullish
        ['O'=>1.1030,'H'=>1.1060,'L'=>1.1025,'C'=>1.1055], // C3 bullish; H=1.1060, L=1.1025 → midpoint=1.10425
        ['O'=>1.1050,'H'=>1.1055,'L'=>1.1035,'C'=>1.1038], // C4 bearish; H=1.1055 >= 1.10425 ✓ STRONG
        ['O'=>1.1038,'H'=>1.1040,'L'=>1.1020,'C'=>1.1022], // C5 bearish
    ];
    $r = calculateTarget($c, 'UP', $fakeTs, []);
    $checkStr("T1 valid",            $r['valid'] ? 'true' : 'false', 'true');
    $checkStr("T1 pullback",         $r['pullback_strength'], 'STRONG');
    $check("T1 final_target",        $r['final_target'], ($c[2]['H'] + $c[2]['L']) / 2.0);
    $checkStr("T1 reason",           $r['target_reason'], 'STRONG_PULLBACK_C3_MIDPOINT');

    // --- T2: Weak SELL (UP) — no news → target = C1 open ---
    echo "\nT2: Weak SELL (UP) — weak pullback, no news → target = C1 open\n";
    $c2t = [
        ['O'=>1.1000,'H'=>1.1020,'L'=>1.0995,'C'=>1.1015], // C1 bullish; C1 open=1.1000
        ['O'=>1.1015,'H'=>1.1035,'L'=>1.1010,'C'=>1.1030], // C2 bullish
        ['O'=>1.1030,'H'=>1.1060,'L'=>1.1025,'C'=>1.1055], // C3 bullish; midpoint=1.10425
        ['O'=>1.1050,'H'=>1.1048,'L'=>1.1040,'C'=>1.1042], // C4 bearish; H=1.1048 < 1.10425 WEAK
        ['O'=>1.1042,'H'=>1.1041,'L'=>1.1030,'C'=>1.1032], // C5 bearish
    ];
    // C4 H=1.1048, C3 midpoint=1.10425 → 1.1048 >= 1.10425 → actually STRONG
    // Let me adjust so it's weak: C4 H must be < 1.10425
    $c2t[2] = ['O'=>1.1030,'H'=>1.1080,'L'=>1.1025,'C'=>1.1055]; // midpoint=(1.1080+1.1025)/2=1.10525
    $c2t[3] = ['O'=>1.1052,'H'=>1.1050,'L'=>1.1040,'C'=>1.1042]; // C4 H=1.1050 < 1.10525 WEAK
    $c2t[4] = ['O'=>1.1042,'H'=>1.1041,'L'=>1.1030,'C'=>1.1032]; // C5 H=1.1041 < 1.10525 WEAK
    $r2 = calculateTarget($c2t, 'UP', $fakeTs, []);
    $checkStr("T2 valid",     $r2['valid'] ? 'true' : 'false', 'true');
    $checkStr("T2 pullback",  $r2['pullback_strength'], 'WEAK');
    $checkStr("T2 news",      $r2['news_found'] ? 'true' : 'false', 'false');
    $check("T2 final_target", $r2['final_target'], $c2t[0]['O']); // C1 open
    $checkStr("T2 reason",    $r2['target_reason'], 'WEAK_PULLBACK_C1_OPEN');

    // --- T3: Weak SELL (UP) + news + prominent upper wick → target = C3 high ---
    echo "\nT3: Weak SELL (UP) + news + C3 upper wick >15% avg → target = C3 high\n";
    // avg_size = ((H1-L1)+(H2-L2)+(H3-L3))/3; wick = C3_H - max(C3_O, C3_C)
    // C1 range=0.0025, C2 range=0.0025, C3 range=0.0055; avg=0.00350
    // C3: O=1.1030, H=1.1085, L=1.1030, C=1.1055 → upper_wick=1.1085-max(1.1030,1.1055)=1.1085-1.1055=0.003
    // 15% of 0.00350 = 0.000525; 0.003 > 0.000525 → prominent ✓
    $c3t = [
        ['O'=>1.1000,'H'=>1.1025,'L'=>1.1000,'C'=>1.1020], // C1 bullish; range=0.0025
        ['O'=>1.1020,'H'=>1.1045,'L'=>1.1020,'C'=>1.1040], // C2 bullish; range=0.0025
        ['O'=>1.1030,'H'=>1.1085,'L'=>1.1030,'C'=>1.1055], // C3 bullish; range=0.0055; midpoint=(1.1085+1.1030)/2=1.10575
        ['O'=>1.1050,'H'=>1.1053,'L'=>1.1040,'C'=>1.1042], // C4 bearish; H=1.1053 < 1.10575 → WEAK
        ['O'=>1.1042,'H'=>1.1044,'L'=>1.1030,'C'=>1.1032], // C5 bearish
    ];
    $newsWithEvent = [['impact' => 2, 'time' => $fakeTs + 120]]; // 2 min after signal
    $r3 = calculateTarget($c3t, 'UP', $fakeTs, $newsWithEvent);
    $checkStr("T3 valid",     $r3['valid'] ? 'true' : 'false', 'true');
    $checkStr("T3 pullback",  $r3['pullback_strength'], 'WEAK');
    $checkStr("T3 news",      $r3['news_found'] ? 'true' : 'false', 'true');
    $checkStr("T3 prominent", $r3['wick_prominent'] ? 'true' : 'false', 'true');
    $check("T3 final_target", $r3['final_target'], $c3t[2]['H']); // C3 high
    $checkStr("T3 reason",    $r3['target_reason'], 'WEAK_PULLBACK_NEWS_PROMINENT_C3_WICK');

    // --- T4: Weak SELL (UP) + news + non-prominent upper wick → target = max(C2_H, C3_H) ---
    echo "\nT4: Weak SELL (UP) + news + C3 upper wick <=15% avg → target = max(C2_H, C3_H)\n";
    // avg_size = 0.00350 (same as T3); wick must be <= 0.000525
    // C3: O=1.1030, H=1.1056, L=1.1030, C=1.1055 → upper_wick=1.1056-1.1055=0.0001; 0.0001 < 0.000525 not prominent
    $c4t = [
        ['O'=>1.1000,'H'=>1.1025,'L'=>1.1000,'C'=>1.1020], // C1
        ['O'=>1.1020,'H'=>1.1070,'L'=>1.1020,'C'=>1.1040], // C2; H=1.1070
        ['O'=>1.1030,'H'=>1.1056,'L'=>1.1030,'C'=>1.1055], // C3; midpoint=(1.1056+1.1030)/2=1.1043; H=1.1056
        ['O'=>1.1040,'H'=>1.1042,'L'=>1.1030,'C'=>1.1032], // C4 bearish; H=1.1042 < 1.1043 → WEAK
        ['O'=>1.1032,'H'=>1.1033,'L'=>1.1020,'C'=>1.1022], // C5 bearish
    ];
    // avg = ((0.0025)+(0.0050)+(0.0026))/3 = 0.0101/3 ≈ 0.003367; wick=0.0001; 15%=0.000505; 0.0001 < 0.000505 ✓
    $r4 = calculateTarget($c4t, 'UP', $fakeTs, $newsWithEvent);
    $checkStr("T4 prominent",   $r4['wick_prominent'] ? 'true' : 'false', 'false');
    $check("T4 final_target",   $r4['final_target'], max($c4t[1]['H'], $c4t[2]['H']));
    $checkStr("T4 reason",      $r4['target_reason'], 'WEAK_PULLBACK_NEWS_NONPROMINENT_C2_C3_EXTREME');

    // --- T5: Strong BUY (DOWN) → target = C3 midpoint ---
    echo "\nT5: Strong BUY (DOWN) — C4/C5 LOW <= C3 midpoint → target = C3 midpoint\n";
    $c5t = [
        ['O'=>1.1050,'H'=>1.1055,'L'=>1.1020,'C'=>1.1025], // C1 bearish
        ['O'=>1.1025,'H'=>1.1030,'L'=>1.1000,'C'=>1.1005], // C2 bearish
        ['O'=>1.1005,'H'=>1.1010,'L'=>1.0970,'C'=>1.0975], // C3 bearish; midpoint=(1.1010+1.0970)/2=1.099
        ['O'=>1.0978,'H'=>1.0990,'L'=>1.0970,'C'=>1.0985], // C4 bullish; L=1.0970 <= 1.099? 1.097<1.099 → STRONG
        ['O'=>1.0985,'H'=>1.0995,'L'=>1.0982,'C'=>1.0992], // C5 bullish
    ];
    $r5 = calculateTarget($c5t, 'DOWN', $fakeTs, []);
    $checkStr("T5 valid",    $r5['valid'] ? 'true' : 'false', 'true');
    $checkStr("T5 pullback", $r5['pullback_strength'], 'STRONG');
    $check("T5 final_target",$r5['final_target'], ($c5t[2]['H'] + $c5t[2]['L']) / 2.0);
    $checkStr("T5 reason",   $r5['target_reason'], 'STRONG_PULLBACK_C3_MIDPOINT');

    // --- T6: Weak BUY (DOWN) — no news → target = C1 open ---
    echo "\nT6: Weak BUY (DOWN) — weak pullback, no news → target = C1 open\n";
    $c6t = [
        ['O'=>1.1050,'H'=>1.1055,'L'=>1.1020,'C'=>1.1025], // C1 bearish; C1 open=1.1050
        ['O'=>1.1025,'H'=>1.1030,'L'=>1.1000,'C'=>1.1005], // C2 bearish
        ['O'=>1.1005,'H'=>1.1010,'L'=>1.0960,'C'=>1.0965], // C3 bearish; midpoint=(1.1010+1.0960)/2=1.0985
        ['O'=>1.0968,'H'=>1.0975,'L'=>1.0965,'C'=>1.0972], // C4 bullish; L=1.0965 > 1.0985? NO, 1.0965 < 1.0985 → STRONG
        ['O'=>1.0972,'H'=>1.0980,'L'=>1.0970,'C'=>1.0978], // C5 bullish
    ];
    // Adjust to make WEAK: C4 L must be > 1.0985
    $c6t[2] = ['O'=>1.1005,'H'=>1.1008,'L'=>1.0980,'C'=>1.0985]; // midpoint=(1.1008+1.0980)/2=1.0994
    $c6t[3] = ['O'=>1.0988,'H'=>1.0995,'L'=>1.0988,'C'=>1.0992]; // C4 L=1.0988 > 1.0994? NO → 1.0988 < 1.0994 STRONG
    // Adjust again
    $c6t[2] = ['O'=>1.1005,'H'=>1.1006,'L'=>1.0990,'C'=>1.0995]; // midpoint=(1.1006+1.0990)/2=1.0998
    $c6t[3] = ['O'=>1.0998,'H'=>1.1002,'L'=>1.0998,'C'=>1.1000]; // C4 L=1.0998 >= 1.0998 → STRONG (L<=midpoint)
    // Make L strictly > midpoint
    $c6t[3] = ['O'=>1.1000,'H'=>1.1004,'L'=>1.1000,'C'=>1.1002]; // C4 L=1.1000 > 1.0998 → WEAK
    $c6t[4] = ['O'=>1.1002,'H'=>1.1006,'L'=>1.1002,'C'=>1.1004]; // C5 L=1.1002 > 1.0998 → WEAK
    $r6 = calculateTarget($c6t, 'DOWN', $fakeTs, []);
    $checkStr("T6 pullback",  $r6['pullback_strength'], 'WEAK');
    $checkStr("T6 news",      $r6['news_found'] ? 'true' : 'false', 'false');
    $check("T6 final_target", $r6['final_target'], $c6t[0]['O']); // C1 open
    $checkStr("T6 reason",    $r6['target_reason'], 'WEAK_PULLBACK_C1_OPEN');

    // --- T7: Weak BUY (DOWN) + news + prominent lower wick → target = C3 low ---
    echo "\nT7: Weak BUY (DOWN) + news + C3 lower wick >15% avg → target = C3 low\n";
    $c7t = [
        ['O'=>1.1050,'H'=>1.1055,'L'=>1.1025,'C'=>1.1030], // C1 bearish; range=0.003
        ['O'=>1.1030,'H'=>1.1035,'L'=>1.1005,'C'=>1.1010], // C2 bearish; range=0.003
        ['O'=>1.1010,'H'=>1.1012,'L'=>1.0950,'C'=>1.1005], // C3 bearish; range=0.0062
        // midpoint=(1.1012+1.0950)/2=1.0981; lower_wick=min(1.1010,1.1005)-1.0950=1.1005-1.0950=0.0055
        // avg_size=((0.003)+(0.003)+(0.0062))/3=0.012/3=0.004; 15%=0.0006; 0.0055>0.0006 → prominent
        ['O'=>1.1006,'H'=>1.1010,'L'=>1.1004,'C'=>1.1008], // C4 bullish; L=1.1004 > 1.0981 → WEAK
        ['O'=>1.1008,'H'=>1.1012,'L'=>1.1006,'C'=>1.1010], // C5 bullish; L=1.1006 > 1.0981 → WEAK
    ];
    $r7 = calculateTarget($c7t, 'DOWN', $fakeTs, $newsWithEvent);
    $checkStr("T7 prominent",   $r7['wick_prominent'] ? 'true' : 'false', 'true');
    $check("T7 final_target",   $r7['final_target'], $c7t[2]['L']); // C3 low
    $checkStr("T7 reason",      $r7['target_reason'], 'WEAK_PULLBACK_NEWS_PROMINENT_C3_WICK');

    // --- T8: Weak BUY (DOWN) + news + non-prominent lower wick → target = min(C2_L, C3_L) ---
    echo "\nT8: Weak BUY (DOWN) + news + C3 lower wick <=15% avg → target = min(C2_L, C3_L)\n";
    $c8t = [
        ['O'=>1.1050,'H'=>1.1055,'L'=>1.1025,'C'=>1.1030], // C1; range=0.003
        ['O'=>1.1030,'H'=>1.1035,'L'=>1.0990,'C'=>1.1010], // C2; L=1.0990; range=0.0045
        ['O'=>1.1010,'H'=>1.1012,'L'=>1.1006,'C'=>1.1008], // C3; L=1.1006; range=0.0006
        // midpoint=(1.1012+1.1006)/2=1.1009; lower_wick=min(1.1010,1.1008)-1.1006=1.1008-1.1006=0.0002
        // avg_size=((0.003)+(0.0045)+(0.0006))/3=0.0081/3=0.0027; 15%=0.000405; 0.0002<0.000405 not prominent
        ['O'=>1.1010,'H'=>1.1015,'L'=>1.1010,'C'=>1.1013], // C4 bullish; L=1.1010 > 1.1009 → WEAK
        ['O'=>1.1013,'H'=>1.1018,'L'=>1.1013,'C'=>1.1016], // C5 bullish; L=1.1013 > 1.1009 → WEAK
    ];
    $r8 = calculateTarget($c8t, 'DOWN', $fakeTs, $newsWithEvent);
    $checkStr("T8 prominent",   $r8['wick_prominent'] ? 'true' : 'false', 'false');
    $check("T8 final_target",   $r8['final_target'], min($c8t[1]['L'], $c8t[2]['L']));
    $checkStr("T8 reason",      $r8['target_reason'], 'WEAK_PULLBACK_NEWS_NONPROMINENT_C2_C3_EXTREME');

    // --- T9: Doji C2 in SELL → invalid setup ---
    echo "\nT9: Doji C2 in SELL setup → SKIPPED_INVALID_C1C2C3_FOR_SELL\n";
    $c9t = [
        ['O'=>1.1000,'H'=>1.1020,'L'=>1.0995,'C'=>1.1015], // C1 bullish
        ['O'=>1.1015,'H'=>1.1030,'L'=>1.1010,'C'=>1.1015], // C2 doji (close==open)
        ['O'=>1.1015,'H'=>1.1040,'L'=>1.1010,'C'=>1.1035], // C3 bullish
        ['O'=>1.1030,'H'=>1.1035,'L'=>1.1020,'C'=>1.1022], // C4
        ['O'=>1.1022,'H'=>1.1025,'L'=>1.1010,'C'=>1.1012], // C5
    ];
    $r9 = calculateTarget($c9t, 'UP', $fakeTs, []);
    $checkStr("T9 valid",  $r9['valid'] ? 'true' : 'false', 'false');
    $checkStr("T9 reason", $r9['target_reason'], 'SKIPPED_INVALID_C1C2C3_FOR_SELL');

    // --- T10: News at exactly t+600 (exclusive end) — must NOT qualify ---
    echo "\nT10: News at signal+600s (boundary) → must NOT qualify (exclusive end)\n";
    $newsAtBoundary = [['impact' => 2, 'time' => $fakeTs + 600]]; // = newsWindowEnd → not < newsWindowEnd
    $r10 = calculateTarget($c2t, 'UP', $fakeTs, $newsAtBoundary);
    $checkStr("T10 news",      $r10['news_found'] ? 'true' : 'false', 'false');
    $checkStr("T10 reason",    $r10['target_reason'], 'WEAK_PULLBACK_C1_OPEN');

    // --- T11: Impact 1 news — must NOT qualify ---
    echo "\nT11: Impact-1 news → must NOT qualify\n";
    $newsImpact1 = [['impact' => 1, 'time' => $fakeTs + 60]];
    $r11 = calculateTarget($c2t, 'UP', $fakeTs, $newsImpact1);
    $checkStr("T11 news",   $r11['news_found'] ? 'true' : 'false', 'false');
    $checkStr("T11 reason", $r11['target_reason'], 'WEAK_PULLBACK_C1_OPEN');

    echo "\n====================================================\n";
    echo " Results: {$pass} passed, {$fail} failed\n";
    echo "====================================================\n";
    echo '</pre>';
    die();
}

// -------------------------------------------------------
// BOOTSTRAP trade_outcome_details
// NEVER create/alter tables in debug or combined PDF mode.
// -------------------------------------------------------
if (!$debugMode && !isset($_GET['combined_pdf'])) {
    $conn->query("
        CREATE TABLE IF NOT EXISTS trade_outcome_details (
            raw_trade_id   INT(11)        NOT NULL,
            pair_name      VARCHAR(20)    DEFAULT NULL,
            trade_result   VARCHAR(20)    DEFAULT NULL,
            signal_evaluation  DATETIME       DEFAULT NULL,
            win_loss_price DECIMAL(10,5)  DEFAULT NULL,
            created_at     TIMESTAMP      DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (raw_trade_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=latin1
    ");
}

// -------------------------------------------------------
// LOAD NEWS EVENTS — UPDATED
//
// Schema assumption (verified from existing WHERE clause):
//   economic_events.event_date  = DATE field
//   economic_events.event_time  = TIME (HH:MM:SS) or DATETIME string, stored/interpreted as IST
//
// If event_time is a TIME-only string (≤ 8 chars), combine with event_date.
// If event_time is a full DATETIME string, use directly.
// All news unix timestamps are derived from IST interpretation.
// -------------------------------------------------------
$newsEvents = []; // Reset/load the selected date-range news events.
$newsRes = $conn->query(
    "SELECT impact, event_date, event_time
     FROM   economic_events
     WHERE  event_date >= '{$startDate}' AND event_date <= '{$endDate}'"
);
if ($newsRes) {
    while ($row = $newsRes->fetch_assoc()) {
        $rawTime = trim($row['event_time']);
        // Pure TIME string = ≤8 chars (HH:MM:SS or HH:MM); combine with event_date
        $timeStr = (strlen($rawTime) <= 8)
            ? $row['event_date'] . ' ' . $rawTime
            : $rawTime; // full DATETIME string

        try {
            $dt = new DateTime($timeStr, $IST);
            $newsEvents[] = ['impact' => (int)$row['impact'], 'time' => $dt->getTimestamp()];
        } catch (Exception $e) {
            // skip malformed rows silently
        }
    }
    $newsRes->free();
}


// ============================================================
// COMBINED PDF REPORT — ?combined_pdf=1
// ============================================================
// One PDF containing every trade in the selected date range.
//
// MEMORY-SAFE / READ-ONLY DESIGN:
//   • No INSERT / UPDATE / DELETE / CREATE TABLE.
//   • Uses MYSQLI_USE_RESULT so the entire SQL result is not buffered.
//   • Processes ONE trade at a time.
//   • Does NOT keep $allRows in memory.
//   • Does NOT keep all PDF pages in PHP memory.
//   • Completed PDF pages are written to a temporary file on disk.
//   • Only the current page + current trade/candles remain in RAM.
//   • Final PDF is streamed directly from the temporary file.
// ============================================================
if (isset($_GET['combined_pdf']) && $_GET['combined_pdf'] === '1') {

    // Keep the combined-report path bounded to the hosting limit.
    // The important memory saving comes from streaming to disk, not
    // from increasing this number.
    ini_set('memory_limit', '512M');
    set_time_limit(0);
    gc_enable();

    class HistoricalPdfWriter {
        private float $W = 841.89;   // A4 landscape points
        private float $H = 595.28;
        private string $content = '';
        private int $pageNo = 0;

        // Only tiny PDF metadata is kept in RAM.
        private array $pageObjects = [];
        private array $offsets = [];
        private int $nextObject = 4;

        private $fh = null;
        private string $tempPath = '';

        public function __construct() {
            $this->tempPath = tempnam(sys_get_temp_dir(), 'histpdf_');

            if ($this->tempPath === false) {
                throw new RuntimeException('Unable to create temporary PDF file.');
            }

            $this->fh = fopen($this->tempPath, 'w+b');

            if (!$this->fh) {
                @unlink($this->tempPath);
                throw new RuntimeException('Unable to open temporary PDF file.');
            }

            fwrite($this->fh, "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n");
        }

        public function __destruct() {
            if (is_resource($this->fh)) {
                fclose($this->fh);
            }

            if ($this->tempPath !== '' && file_exists($this->tempPath)) {
                @unlink($this->tempPath);
            }
        }

        public function addPage(): void {
            if ($this->pageNo > 0) {
                $this->flushCurrentPage();
            }

            $this->pageNo++;
            $this->content = '';

            $this->setLineWidth(0.6);
            $this->setStrokeGray(0.0);
            $this->setFillGray(0.0);
        }

        /**
         * Writes the completed page directly to disk.
         *
         * This is the key memory fix:
         * the old implementation stored every page in $pages[].
         */
        private function flushCurrentPage(): void {
            $pageObj   = $this->nextObject++;
            $streamObj = $this->nextObject++;

            $pageOffset = ftell($this->fh);
            if ($pageOffset === false) {
                throw new RuntimeException('Unable to get PDF file position.');
            }

            $this->offsets[$pageObj] = $pageOffset;

            fwrite(
                $this->fh,
                $pageObj . " 0 obj\n" .
                "<< /Type /Page /Parent 2 0 R " .
                "/MediaBox [0 0 {$this->W} {$this->H}] " .
                "/Resources << /Font << /F1 3 0 R >> >> " .
                "/Contents {$streamObj} 0 R >>\n" .
                "endobj\n"
            );

            $streamOffset = ftell($this->fh);
            if ($streamOffset === false) {
                throw new RuntimeException('Unable to get PDF stream position.');
            }

            $this->offsets[$streamObj] = $streamOffset;

            $len = strlen($this->content);

            fwrite(
                $this->fh,
                $streamObj . " 0 obj\n" .
                "<< /Length {$len} >>\n" .
                "stream\n"
            );

            fwrite($this->fh, $this->content);
            fwrite($this->fh, "endstream\nendobj\n");

            $this->pageObjects[] = $pageObj;

            // Release the completed page immediately.
            $this->content = '';
        }

        /**
         * Finish the PDF.
         *
         * Returns the temporary PDF path instead of returning the entire
         * PDF as one giant PHP string.
         */
        public function finish(): string {
            if ($this->pageNo > 0) {
                $this->flushCurrentPage();
            }

            // Object 2: Pages tree.
            // Object order does not matter in PDF, so this can be written
            // after all page objects are already on disk.
            $offset = ftell($this->fh);
            if ($offset === false) {
                throw new RuntimeException('Unable to get PDF position.');
            }

            $this->offsets[2] = $offset;

            $kids = [];
            foreach ($this->pageObjects as $pageObj) {
                $kids[] = $pageObj . ' 0 R';
            }

            fwrite(
                $this->fh,
                "2 0 obj\n" .
                "<< /Type /Pages /Kids [" . implode(' ', $kids) . "] " .
                "/Count " . count($this->pageObjects) . " >>\n" .
                "endobj\n"
            );

            // Object 3: Helvetica font.
            $offset = ftell($this->fh);
            if ($offset === false) {
                throw new RuntimeException('Unable to get PDF position.');
            }

            $this->offsets[3] = $offset;

            fwrite(
                $this->fh,
                "3 0 obj\n" .
                "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\n" .
                "endobj\n"
            );

            // Object 1: catalog.
            $offset = ftell($this->fh);
            if ($offset === false) {
                throw new RuntimeException('Unable to get PDF position.');
            }

            $this->offsets[1] = $offset;

            fwrite(
                $this->fh,
                "1 0 obj\n" .
                "<< /Type /Catalog /Pages 2 0 R >>\n" .
                "endobj\n"
            );

            $xref = ftell($this->fh);
            if ($xref === false) {
                throw new RuntimeException('Unable to get PDF xref position.');
            }

            $objectCount = $this->nextObject;

            fwrite(
                $this->fh,
                "xref\n0 {$objectCount}\n" .
                "0000000000 65535 f \n"
            );

            for ($n = 1; $n < $objectCount; $n++) {
                $off = $this->offsets[$n] ?? 0;
                fwrite($this->fh, sprintf("%010d 00000 n \n", $off));
            }

            fwrite(
                $this->fh,
                "trailer\n" .
                "<< /Size {$objectCount} /Root 1 0 R >>\n" .
                "startxref\n{$xref}\n" .
                "%%EOF"
            );

            fflush($this->fh);

            return $this->tempPath;
        }

        public function deleteTempFile(): void {
            if (is_resource($this->fh)) {
                fclose($this->fh);
                $this->fh = null;
            }

            if ($this->tempPath !== '' && file_exists($this->tempPath)) {
                @unlink($this->tempPath);
            }

            $this->tempPath = '';
        }

        private function esc(string $s): string {
            $s = preg_replace('/[^\x20-\x7E\n\r\t]/', '?', $s);
            return str_replace(
                ['\\','(',')'],
                ['\\\\','\\(','\\)'],
                $s
            );
        }

        public function text(float $x,float $y,string $s,float $size=8): void {
            $this->content .=
                "BT /F1 {$size} Tf 1 0 0 1 {$x} {$y} Tm (" .
                $this->esc($s) .
                ") Tj ET\n";
        }

        public function line(float $x1,float $y1,float $x2,float $y2): void {
            $this->content .= "{$x1} {$y1} m {$x2} {$y2} l S\n";
        }

        public function rect(
            float $x,
            float $y,
            float $w,
            float $h,
            bool $fill=false
        ): void {
            $this->content .=
                "{$x} {$y} {$w} {$h} re " .
                ($fill ? 'f' : 'S') .
                "\n";
        }

        public function setStrokeGray(float $g): void {
            $this->content .= $g . " G\n";
        }

        public function setFillGray(float $g): void {
            $this->content .= $g . " g\n";
        }

        // RGB helpers used by the full-session trade chart.
        public function setStrokeRGB(float $r, float $g, float $b): void {
            $this->content .= $r . " " . $g . " " . $b . " RG\n";
        }

        public function setFillRGB(float $r, float $g, float $b): void {
            $this->content .= $r . " " . $g . " " . $b . " rg\n";
        }

        public function setLineWidth(float $w): void {
            $this->content .= $w . " w\n";
        }

        public function setDash(bool $on): void {
            $this->content .= $on
                ? "[4 3] 0 d\n"
                : "[] 0 d\n";
        }

        public function width(): float {
            return $this->W;
        }

        public function height(): float {
            return $this->H;
        }
    }

    function pdfMoney($v): string {
        return is_numeric($v)
            ? number_format((float)$v, 5, '.', '')
            : '-';
    }

    function pdfWrap(string $text, int $maxChars = 110): array {
        $text = trim(preg_replace('/\s+/', ' ', $text));

        if ($text === '') {
            return [''];
        }

        $words = preg_split('/\s+/', $text);
        $lines = [];
        $line = '';

        foreach ($words as $w) {
            if (strlen($line) + strlen($w) + 1 <= $maxChars) {
                $line .= ($line === '' ? '' : ' ') . $w;
            } else {
                $lines[] = $line;
                $line = $w;
            }
        }

        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }

    try {
        $pdf = new HistoricalPdfWriter();

        // -------------------------------------------------------
        // FIRST PAGE — report introduction.
        // The final summary is added after all trades are processed,
        // because calculating it first would require a second full pass.
        // -------------------------------------------------------
        $pdf->addPage();
        $pdf->text(36,555,'HISTORICAL TRADING EVALUATION — COMBINED REPORT',18);
        $pdf->text(36,535,"Range: {$startDate} to {$endDate} IST",10);
        $pdf->text(36,518,'READ-ONLY REPORT — no database writes are performed by this mode.',9);
        $pdf->text(36,495,'MEMORY-SAFE MODE — trades and PDF pages are processed one at a time.',9);
        $pdf->text(36,478,'The final summary page is appended after all trades are evaluated.',9);

        $pdf->text(36,445,'Report contents per trade:',12);

        $items = [
            'Signal / pair / direction / DB result',
            'C1–C5 OHLC',
            'C1–C3 direction validation',
            'C4/C5 pullback validation',
            'C3 midpoint + strong/weak',
            'News + wick override data',
            'Stored target vs recalculated target',
            'Calculated result + reason',
            'IST timing + resolution',
            'Full 5-minute chart: setup → signal → outcome → 21:30 IST',
        ];

        $yy = 420;
        foreach ($items as $it) {
            $pdf->text(55,$yy,'• '.$it,9);
            $yy -= 18;
        }

        // -------------------------------------------------------
        // FETCH ALL SELECTED TRADES WITHOUT MYSQL BUFFERING.
        // IMPORTANT:
        // No other DB query is executed while this unbuffered result
        // is active. News was already loaded above.
        // -------------------------------------------------------
        $safeStart = $conn->real_escape_string($startDate);
        $safeEnd   = $conn->real_escape_string($endDate);

        $pdfSql = "
            SELECT
                p.raw_trade_id,
                p.pair_name,
                p.price_target AS stored_target,
                p.trade_direction,
                p.signal_generation_ist,
                p.trade_result AS db_trade_result,

                r.O1,r.H1,r.L1,r.C1,
                r.O2,r.H2,r.L2,r.C2,
                r.O3,r.H3,r.L3,r.C3,
                r.O4,r.H4,r.L4,r.C4,
                r.O5,r.H5,r.L5,r.C5

            FROM prediction_trade_data p
            INNER JOIN raw_trade_data r
                ON p.raw_trade_id = r.id

            WHERE p.signal_generation_ist >= '{$safeStart} 00:00:00'
              AND p.signal_generation_ist <= '{$safeEnd} 23:59:59'

            ORDER BY p.raw_trade_id ASC
        ";

        $pdfRes = $conn->query($pdfSql, MYSQLI_USE_RESULT);

        if (!$pdfRes) {
            throw new RuntimeException(
                'Combined PDF query failed: ' . $conn->error
            );
        }

        $summary = [
            'total'                => 0,
            'win'                  => 0,
            'loss'                 => 0,
            'pending'              => 0,
            'setup_not_formed'     => 0,
            'invalid_window'       => 0,
            'skipped_invalid_setup'=> 0,
            'error'                => 0,
        ];

        $tradePageCount = 0;

        // -------------------------------------------------------
        // PROCESS ONE TRADE AT A TIME.
        // There is deliberately NO $allRows[] here.
        // -------------------------------------------------------
        while ($tr = $pdfRes->fetch_assoc()) {

            $pair  = (string)$tr['pair_name'];
            $dir   = (string)$tr['trade_direction'];
            $alert = (string)$tr['signal_generation_ist'];

            try {
                $sdt = new DateTime($alert, $IST);
            } catch (Exception $e) {
                $summary['error']++;
                continue;
            }

            $sts   = $sdt->getTimestamp();
            $sdate = $sdt->format('Y-m-d');

            $sess = (new DateTime(
                $sdate . ' 21:30:00',
                $IST
            ))->getTimestamp();

            // ---------------------------------------------------
            // Build setup.
            // ---------------------------------------------------
            $setup = [
                [
                    'O'=>(float)$tr['O1'],
                    'H'=>(float)$tr['H1'],
                    'L'=>(float)$tr['L1'],
                    'C'=>(float)$tr['C1']
                ],
                [
                    'O'=>(float)$tr['O2'],
                    'H'=>(float)$tr['H2'],
                    'L'=>(float)$tr['L2'],
                    'C'=>(float)$tr['C2']
                ],
                [
                    'O'=>(float)$tr['O3'],
                    'H'=>(float)$tr['H3'],
                    'L'=>(float)$tr['L3'],
                    'C'=>(float)$tr['C3']
                ],
                [
                    'O'=>(float)$tr['O4'],
                    'H'=>(float)$tr['H4'],
                    'L'=>(float)$tr['L4'],
                    'C'=>(float)$tr['C4']
                ],
                [
                    'O'=>(float)$tr['O5'],
                    'H'=>(float)$tr['H5'],
                    'L'=>(float)$tr['L5'],
                    'C'=>(float)$tr['C5']
                ],
            ];

            $meta = calculateTarget(
                $setup,
                $dir,
                $sts,
                is_array($newsEvents) ? $newsEvents : []
            );

            $csv = getHistoricalCsvPath($pair, $alert);

            $candles = file_exists($csv)
                ? fetchHistoricalCandles($csv, $sts, $sess)
                : [];

            $eval = null;

            if ($meta['valid'] && !empty($candles)) {
                $eval = evaluatePatternTrade(
                    $candles,
                    $dir,
                    (float)$meta['final_target'],
                    $sts,
                    $sess,
                    is_array($newsEvents) ? $newsEvents : []
                );
            }

            $calc = $eval['result']
                ?? ($meta['valid'] ? 'error' : 'setup_not_formed');

            if (($calc === 'win' || $calc === 'loss')
                && isset($eval['time'])) {

                $rdt = (new DateTime('@'.$eval['time']))
                    ->setTimezone($IST);

                if (
                    $rdt->format('Y-m-d') !== $sdate ||
                    $rdt->getTimestamp() > $sess
                ) {
                    $calc = 'invalid_window';
                }
            }

            $summary['total']++;

            if (isset($summary[$calc])) {
                $summary[$calc]++;
            } else {
                $summary['error']++;
            }

            // ---------------------------------------------------
            // TRADE PAGE — written immediately to PDF.
            // ---------------------------------------------------
            $pdf->addPage();
            $tradePageCount++;

            $id = (int)$tr['raw_trade_id'];

            $pdf->text(
                30,
                565,
                "TRADE #{$id} — {$pair} — {$dir}",
                15
            );

            $dbResult = $tr['db_trade_result'] ?? 'NULL';

            $pdf->text(
                30,
                548,
                'Signal IST: '.$sdt->format('Y-m-d H:i:s').
                ' | DB result: '.$dbResult.
                ' | Calculated: '.strtoupper($calc),
                9
            );

            $pdf->line(30,540,812,540);

            $leftX = 30;
            $yy = 520;

            $validC1C3 = $meta['valid'];

            $opp = $dir === 'UP'
                ? (
                    $setup[3]['C'] < $setup[3]['O'] &&
                    $setup[4]['C'] < $setup[4]['O']
                  )
                : (
                    $setup[3]['C'] > $setup[3]['O'] &&
                    $setup[4]['C'] > $setup[4]['O']
                  );

            $openOK = $dir === 'UP'
                ? (
                    $setup[3]['L'] > $setup[2]['O'] &&
                    $setup[4]['L'] > $setup[2]['O']
                  )
                : (
                    $setup[3]['H'] < $setup[2]['O'] &&
                    $setup[4]['H'] < $setup[2]['O']
                  );

            $pdf->text(
                $leftX,
                $yy,
                'SETUP / TARGET DETAILS',
                10
            );
            $yy -= 15;

            $details = [
                'C1-C3 direction: '.($validC1C3?'VALID':'INVALID'),
                'C4-C5 opposite colour: '.($opp?'YES':'NO'),
                'Pullback avoids C3 open: '.($openOK?'YES':'NO'),
                'C3 midpoint: '.pdfMoney($meta['c3_midpoint']),
                'Pullback strength: '.($meta['pullback_strength']??'-'),
                'Target reason: '.($meta['target_reason']??'-'),
                'Stored target: '.pdfMoney($tr['stored_target']),
                'Recalculated target: '.pdfMoney($meta['final_target']),
                'Target difference: '.pdfMoney(
                    abs(
                        (float)$tr['stored_target'] -
                        (float)($meta['final_target'] ?? 0)
                    )
                ),
                'News: '.(
                    $meta['news_found']
                    ? 'Impact '.$meta['news_impact'].
                      ' @ '.$meta['news_time_ist'].' IST'
                    : 'None in next 10 min'
                ),
                'Avg C1-C3 range: '.pdfMoney($meta['avg_size']),
                'C3 wick: '.pdfMoney($meta['wick_size']).
                    ' | prominent: '.
                    ($meta['wick_prominent']?'YES':'NO'),
                'Calculated result: '.strtoupper($calc).
                    ' | '.($eval['reason']??$meta['target_reason']),
            ];

            foreach ($details as $d) {
                $pdf->text($leftX,$yy,$d,8);
                $yy -= 13;
            }

            // ---------------------------------------------------
            // OHLC
            // ---------------------------------------------------
            $pdf->text(30,325,'CANDLE OHLC',10);

            $cy = 310;
            $cx = 30;

            foreach ($setup as $i=>$c) {
                $pdf->text(
                    $cx,
                    $cy,
                    'C'.($i+1).' O '.$c['O'].' H '.$c['H'],
                    7
                );

                $pdf->text(
                    $cx,
                    $cy-11,
                    'L '.$c['L'].' C '.$c['C'],
                    7
                );

                $cx += 155;
            }

            // ---------------------------------------------------
            // FULL TRADE TIMELINE CANDLE CHART
            //
            // Shows:
            //   • C1-C5 setup candles
            //   • signal candle
            //   • every 5-minute candle through 21:30 IST
            //   • breaking candle
            //   • entry / confirmation candle
            //   • actual WIN / LOSS candle
            //   • exact WIN / LOSS timestamp
            //   • C3 midpoint and recalculated target
            //   • 21:30 IST session boundary
            // ---------------------------------------------------

            $chartX = 30;
            $chartY = 55;
            $chartW = 782;
            $chartH = 270;

            // Keep the setup context (C1-C5), then show every candle
            // from the signal candle through the 21:30 IST session end.
            $chartStartIndex = max(
                0,
                ($alertIndex ?? 0) - 4
            );

            $chartCandles = [];

            foreach ($candles as $ci => $cc) {
                if ($ci < $chartStartIndex) {
                    continue;
                }

                // The evaluator is valid only through the 21:30 IST
                // session boundary. Do not draw candles after it.
                if ($cc['time'] > $sess) {
                    break;
                }

                $chartCandles[] = [
                    'index' => $ci,
                    'time'  => $cc['time'],
                    'open'  => $cc['open'],
                    'high'  => $cc['high'],
                    'low'   => $cc['low'],
                    'close' => $cc['close'],
                ];
            }

            // Find the actual alert candle inside the loaded candle array.
            $alertIndex = -1;
            foreach ($candles as $ci => $cc) {
                if (
                    $sts >= $cc['time'] &&
                    $sts < ($cc['time'] + 300)
                ) {
                    $alertIndex = $ci;
                    break;
                }
            }

            // Rebuild the chart slice now that alertIndex is known.
            $chartCandles = [];
            $chartStartIndex = ($alertIndex >= 4) ? $alertIndex - 4 : 0;

            foreach ($candles as $ci => $cc) {
                if ($ci < $chartStartIndex) {
                    continue;
                }
                if ($cc['time'] > $sess) {
                    break;
                }
                $chartCandles[] = [
                    'index' => $ci,
                    'time'  => $cc['time'],
                    'open'  => $cc['open'],
                    'high'  => $cc['high'],
                    'low'   => $cc['low'],
                    'close' => $cc['close'],
                ];
            }

            $setupIndexMap = [];
            if ($alertIndex >= 4) {
                $setupIndexMap = [
                    $alertIndex - 4 => 'C1',
                    $alertIndex - 3 => 'C2',
                    $alertIndex - 2 => 'C3',
                    $alertIndex - 1 => 'C4',
                    $alertIndex     => 'C5',
                ];
            }

            // Work out the evaluator's breaking / entry / outcome candles.
            $outcomeTs  = isset($eval['time']) ? (int)$eval['time'] : null;
            $breakingTs = null;
            $entryTs    = null;

            if (
                ($calc === 'win' || $calc === 'loss') &&
                $outcomeTs !== null
            ) {
                $reasonText = strtolower((string)($eval['reason'] ?? ''));

                if (strpos($reasonText, 'direct win') !== false) {
                    // Breaking candle -> next candle is the outcome/entry.
                    $breakingTs = $outcomeTs - 300;
                    $entryTs    = $outcomeTs;
                } else {
                    // MTG1 / Failed: breaking -> entry -> outcome.
                    $breakingTs = $outcomeTs - 600;
                    $entryTs    = $outcomeTs - 300;
                }
            }

            $chartPrices = [];

            foreach ($chartCandles as $cc) {
                $chartPrices[] = $cc['high'];
                $chartPrices[] = $cc['low'];
            }

            if ($meta['c3_midpoint'] !== null) {
                $chartPrices[] = (float)$meta['c3_midpoint'];
            }

            if ($meta['final_target'] !== null) {
                $chartPrices[] = (float)$meta['final_target'];
            }

            if (!empty($chartPrices)) {
                $minP = min($chartPrices);
                $maxP = max($chartPrices);
            } else {
                $minP = 0.0;
                $maxP = 1.0;
            }

            $priceRange = $maxP - $minP;
            $pad = $priceRange > 0
                ? $priceRange * 0.08
                : 0.001;

            $minP -= $pad;
            $maxP += $pad;

            // Title above the chart.
            $pdf->text(
                $chartX,
                $chartY + $chartH + 32,
                htmlspecialchars(
                    $pair.' — 5 Minute Candles — '.
                    $sdate.' — Signal '.$sdt->format('H:i').' IST → 21:30 IST'
                ),
                11
            );

            // Outcome summary at the top-right of the chart.
            $outcomeLabel = strtoupper($calc);
            if ($calc === 'win' && $outcomeTs !== null) {
                $od = (new DateTime('@'.$outcomeTs))->setTimezone($IST);
                $outcomeLabel .= ' @ '.$od->format('H:i:s').' IST';
            } elseif ($calc === 'loss' && $outcomeTs !== null) {
                $od = (new DateTime('@'.$outcomeTs))->setTimezone($IST);
                $outcomeLabel .= ' @ '.$od->format('H:i:s').' IST';
            }

            $pdf->text(
                610,
                $chartY + $chartH + 32,
                'RESULT: '.$outcomeLabel,
                10
            );

            // Plot coordinate helpers.
            $py = function($p) use (
                $chartY,
                $chartH,
                $minP,
                $maxP
            ) {
                return $chartY +
                    (($p-$minP)/($maxP-$minP))*$chartH;
            };

            // Background / border.
            $pdf->setFillGray(0.97);
            $pdf->rect(
                $chartX,
                $chartY,
                $chartW,
                $chartH,
                true
            );
            $pdf->setFillGray(0.0);
            $pdf->setStrokeGray(0.75);
            $pdf->rect(
                $chartX,
                $chartY,
                $chartW,
                $chartH,
                false
            );
            $pdf->setStrokeGray(0.0);

            $count = count($chartCandles);

            if ($count > 0) {

                $step = $chartW / max(1, $count);
                $bodyW = max(
                    2.0,
                    min(9.0, $step * 0.58)
                );

                // Horizontal grid / price labels.
                $pdf->setStrokeGray(0.88);

                for ($g = 0; $g <= 5; $g++) {
                    $p = $minP + (($maxP-$minP) * $g / 5.0);
                    $gy = $py($p);

                    $pdf->line(
                        $chartX,
                        $gy,
                        $chartX+$chartW,
                        $gy
                    );

                    $pdf->setStrokeGray(0.0);
                    $pdf->text(
                        2,
                        $gy-3,
                        number_format($p,5,'.',''),
                        6
                    );
                    $pdf->setStrokeGray(0.88);
                }

                $pdf->setStrokeGray(0.0);

                // Candle drawing.
                foreach ($chartCandles as $localIndex => $cc) {

                    $globalIndex = $cc['index'];

                    $x = $chartX +
                         ($localIndex + 0.5) * $step;

                    $yo = $py($cc['open']);
                    $yc = $py($cc['close']);
                    $yh = $py($cc['high']);
                    $yl = $py($cc['low']);

                    $isBull = $cc['close'] >= $cc['open'];

                    $isSetup = isset(
                        $setupIndexMap[$globalIndex]
                    );

                    $isSignal = (
                        $globalIndex === $alertIndex
                    );

                    $isBreaking = (
                        $breakingTs !== null &&
                        $cc['time'] === $breakingTs
                    );

                    $isEntry = (
                        $entryTs !== null &&
                        $cc['time'] === $entryTs
                    );

                    $isOutcome = (
                        $outcomeTs !== null &&
                        $cc['time'] === $outcomeTs &&
                        ($calc === 'win' || $calc === 'loss')
                    );

                    // Priority:
                    // outcome > entry > breaking > signal > setup > normal.
                    if ($isOutcome) {
                        if ($calc === 'win') {
                            $pdf->setStrokeRGB(0.00,0.55,0.10);
                            $pdf->setFillRGB(0.25,0.78,0.35);
                        } else {
                            $pdf->setStrokeRGB(0.75,0.00,0.00);
                            $pdf->setFillRGB(1.00,0.25,0.25);
                        }
                    } elseif ($isEntry) {
                        $pdf->setStrokeRGB(0.85,0.55,0.00);
                        $pdf->setFillRGB(1.00,0.80,0.25);
                    } elseif ($isBreaking) {
                        $pdf->setStrokeRGB(0.95,0.35,0.00);
                        $pdf->setFillRGB(1.00,0.55,0.10);
                    } elseif ($isSignal) {
                        $pdf->setStrokeRGB(0.45,0.00,0.70);
                        $pdf->setFillRGB(0.70,0.25,0.85);
                    } elseif ($isSetup) {
                        $pdf->setStrokeRGB(0.05,0.25,0.80);
                        $pdf->setFillRGB(0.30,0.55,1.00);
                    } elseif ($isBull) {
                        $pdf->setStrokeRGB(0.05,0.45,0.20);
                        $pdf->setFillRGB(0.55,0.78,0.60);
                    } else {
                        $pdf->setStrokeRGB(0.75,0.05,0.05);
                        $pdf->setFillRGB(1.00,0.55,0.55);
                    }

                    // Wick.
                    $pdf->setLineWidth(
                        ($isOutcome || $isBreaking || $isEntry || $isSignal)
                            ? 1.4
                            : 0.7
                    );

                    $pdf->line(
                        $x,
                        $yl,
                        $x,
                        $yh
                    );

                    // Body.
                    $bodyY = min($yo,$yc);
                    $bodyH = max(
                        1.2,
                        abs($yc-$yo)
                    );

                    $pdf->rect(
                        $x-$bodyW/2,
                        $bodyY,
                        $bodyW,
                        $bodyH,
                        true
                    );

                    // Outline important candles.
                    if (
                        $isOutcome ||
                        $isEntry ||
                        $isBreaking ||
                        $isSignal
                    ) {
                        $pdf->setStrokeRGB(0.0,0.0,0.0);
                        $pdf->setLineWidth(1.0);

                        $pdf->rect(
                            $x-$bodyW/2-1.2,
                            $bodyY-1.2,
                            $bodyW+2.4,
                            $bodyH+2.4,
                            false
                        );
                    }

                    // Restore normal black stroke after each candle.
                    $pdf->setStrokeRGB(0.0,0.0,0.0);
                    $pdf->setFillGray(0.0);
                    $pdf->setLineWidth(0.6);

                    // C1-C5 labels below the chart.
                    if ($isSetup) {
                        $pdf->text(
                            $x-7,
                            $chartY-12,
                            $setupIndexMap[$globalIndex],
                            6
                        );
                    }

                    // Time labels: every ~30 minutes, plus all important candles.
                    $importantTime =
                        $isSignal ||
                        $isBreaking ||
                        $isEntry ||
                        $isOutcome;

                    if (
                        $importantTime ||
                        ($localIndex % 6 === 0) ||
                        $localIndex === $count-1
                    ) {
                        $td = (new DateTime('@'.$cc['time']))
                            ->setTimezone($IST);

                        $pdf->text(
                            $x-12,
                            $chartY-24,
                            $td->format('H:i'),
                            6
                        );
                    }
                }

                // C3 midpoint.
                if ($meta['c3_midpoint'] !== null) {
                    $pdf->setStrokeRGB(0.05,0.30,0.90);
                    $pdf->setDash(true);

                    $midY = $py(
                        (float)$meta['c3_midpoint']
                    );

                    $pdf->line(
                        $chartX,
                        $midY,
                        $chartX+$chartW,
                        $midY
                    );

                    $pdf->setDash(false);
                    $pdf->setStrokeRGB(0.0,0.0,0.0);

                    $pdf->text(
                        $chartX+$chartW-125,
                        $midY+4,
                        'C3 MID '.
                        pdfMoney($meta['c3_midpoint']),
                        7
                    );
                }

                // Target.
                if ($meta['final_target'] !== null) {
                    $pdf->setStrokeRGB(0.10,0.10,0.10);
                    $pdf->setDash(true);

                    $targetY = $py(
                        (float)$meta['final_target']
                    );

                    $pdf->line(
                        $chartX,
                        $targetY,
                        $chartX+$chartW,
                        $targetY
                    );

                    $pdf->setDash(false);
                    $pdf->setStrokeRGB(0.0,0.0,0.0);

                    $pdf->text(
                        $chartX+$chartW-125,
                        $targetY-10,
                        'TARGET '.
                        pdfMoney($meta['final_target']),
                        7
                    );
                }

                // Session-end vertical boundary at exactly 21:30 IST.
                $sessionX = null;

                foreach ($chartCandles as $localIndex => $cc) {
                    if ($sess >= $cc['time'] &&
                        $sess < ($cc['time'] + 300)
                    ) {
                        $sessionX =
                            $chartX +
                            ($localIndex + 0.5) * $step;
                        break;
                    }
                }

                // If 21:30 is exactly the first candle after the displayed
                // range, put the boundary at the right edge.
                if ($sessionX === null) {
                    $lastVisible = end($chartCandles);

                    if (
                        $lastVisible &&
                        $sess >= $lastVisible['time']
                    ) {
                        $sessionX = $chartX+$chartW;
                    }
                }

                if ($sessionX !== null) {
                    $pdf->setStrokeRGB(0.20,0.20,0.20);
                    $pdf->setDash(true);

                    $pdf->line(
                        $sessionX,
                        $chartY,
                        $sessionX,
                        $chartY+$chartH
                    );

                    $pdf->setDash(false);
                    $pdf->setStrokeRGB(0.0,0.0,0.0);

                    $pdf->text(
                        min($sessionX-35,$chartX+$chartW-70),
                        $chartY+$chartH-12,
                        'SESSION END',
                        7
                    );

                    $pdf->text(
                        min($sessionX-25,$chartX+$chartW-55),
                        $chartY+$chartH-24,
                        '21:30',
                        7
                    );
                }

                // Explicit signal marker.
                if ($alertIndex >= 0) {
                    foreach ($chartCandles as $localIndex => $cc) {
                        if ($cc['index'] !== $alertIndex) {
                            continue;
                        }

                        $sx =
                            $chartX +
                            ($localIndex + 0.5) * $step;

                        $pdf->setStrokeRGB(0.45,0.00,0.70);
                        $pdf->setDash(true);

                        $pdf->line(
                            $sx,
                            $chartY,
                            $sx,
                            $chartY+$chartH
                        );

                        $pdf->setDash(false);
                        $pdf->setStrokeRGB(0.0,0.0,0.0);

                        $pdf->text(
                            max($chartX,$sx-22),
                            $chartY+$chartH-12,
                            'SIGNAL',
                            7
                        );

                        $pdf->text(
                            max($chartX,$sx-22),
                            $chartY+$chartH-24,
                            $sdt->format('H:i'),
                            7
                        );

                        break;
                    }
                }

                // Explicit WIN / LOSS marker and exact time.
                if (
                    $outcomeTs !== null &&
                    ($calc === 'win' || $calc === 'loss')
                ) {
                    foreach ($chartCandles as $localIndex => $cc) {
                        if ($cc['time'] !== $outcomeTs) {
                            continue;
                        }

                        $ox =
                            $chartX +
                            ($localIndex + 0.5) * $step;

                        $od = (new DateTime('@'.$outcomeTs))
                            ->setTimezone($IST);

                        if ($calc === 'win') {
                            $pdf->setFillRGB(0.00,0.55,0.10);
                            $pdf->setStrokeRGB(0.00,0.35,0.05);
                            $label = 'WIN';
                        } else {
                            $pdf->setFillRGB(0.80,0.00,0.00);
                            $pdf->setStrokeRGB(0.55,0.00,0.00);
                            $label = 'LOSS';
                        }

                        // Small result callout box.
                        $boxW = 62;
                        $boxH = 25;
                        $boxX = max(
                            $chartX,
                            min(
                                $chartX+$chartW-$boxW,
                                $ox-$boxW/2
                            )
                        );
                        $boxY = $chartY+$chartH+2;

                        $pdf->rect(
                            $boxX,
                            $boxY,
                            $boxW,
                            $boxH,
                            true
                        );

                        $pdf->setStrokeRGB(0.0,0.0,0.0);
                        $pdf->setFillGray(0.0);

                        $pdf->text(
                            $boxX+18,
                            $boxY+14,
                            $label,
                            9
                        );

                        $pdf->text(
                            $boxX+7,
                            $boxY+4,
                            $od->format('H:i:s'),
                            7
                        );

                        // Arrow from callout to the actual outcome candle.
                        $pdf->line(
                            $boxX+$boxW/2,
                            $boxY,
                            $ox,
                            $py($cc['high'])+8
                        );

                        break;
                    }
                }

                // Breaking marker.
                if ($breakingTs !== null) {
                    foreach ($chartCandles as $localIndex => $cc) {
                        if ($cc['time'] !== $breakingTs) {
                            continue;
                        }

                        $bx =
                            $chartX +
                            ($localIndex + 0.5) * $step;

                        $bd = (new DateTime('@'.$breakingTs))
                            ->setTimezone($IST);

                        $pdf->text(
                            max($chartX,$bx-22),
                            $chartY+$chartH+2,
                            'BREAK',
                            6
                        );

                        $pdf->text(
                            max($chartX,$bx-22),
                            $chartY+$chartH-9,
                            $bd->format('H:i'),
                            6
                        );

                        break;
                    }
                }

                // Entry / confirmation marker.
                if ($entryTs !== null) {
                    foreach ($chartCandles as $localIndex => $cc) {
                        if ($cc['time'] !== $entryTs) {
                            continue;
                        }

                        $ex =
                            $chartX +
                            ($localIndex + 0.5) * $step;

                        $ed = (new DateTime('@'.$entryTs))
                            ->setTimezone($IST);

                        $pdf->text(
                            max($chartX,$ex-20),
                            $chartY+$chartH+2,
                            'ENTRY',
                            6
                        );

                        $pdf->text(
                            max($chartX,$ex-20),
                            $chartY+$chartH-9,
                            $ed->format('H:i'),
                            6
                        );

                        break;
                    }
                }

                // Compact legend under the chart.
                $legendY = 18;

                $pdf->setFillRGB(0.30,0.55,1.00);
                $pdf->rect(30,$legendY,9,9,true);
                $pdf->setFillGray(0.0);
                $pdf->text(43,$legendY+1,'C1-C5 setup',6);

                $pdf->setFillRGB(0.70,0.25,0.85);
                $pdf->rect(120,$legendY,9,9,true);
                $pdf->setFillGray(0.0);
                $pdf->text(133,$legendY+1,'Signal',6);

                $pdf->setFillRGB(1.00,0.55,0.10);
                $pdf->rect(175,$legendY,9,9,true);
                $pdf->setFillGray(0.0);
                $pdf->text(188,$legendY+1,'Breaking',6);

                $pdf->setFillRGB(1.00,0.80,0.25);
                $pdf->rect(245,$legendY,9,9,true);
                $pdf->setFillGray(0.0);
                $pdf->text(258,$legendY+1,'Entry',6);

                $pdf->setFillRGB(0.25,0.78,0.35);
                $pdf->rect(295,$legendY,9,9,true);
                $pdf->setFillGray(0.0);
                $pdf->text(308,$legendY+1,'WIN',6);

                $pdf->setFillRGB(1.00,0.25,0.25);
                $pdf->rect(340,$legendY,9,9,true);
                $pdf->setFillGray(0.0);
                $pdf->text(353,$legendY+1,'LOSS',6);

                $pdf->setStrokeRGB(0.10,0.10,0.10);
                $pdf->setDash(true);
                $pdf->line(395,$legendY+4,425,$legendY+4);
                $pdf->setDash(false);
                $pdf->setStrokeRGB(0.0,0.0,0.0);
                $pdf->text(430,$legendY+1,'Target / midpoint guides',6);
            }

            $pdf->text(
                30,
                45,
                'All timestamps are IST. Unix timestamps are used internally only for candle/news comparisons.',
                7
            );

            // ---------------------------------------------------
            // IMPORTANT MEMORY CLEANUP.
            // The next trade starts with a clean working set.
            // ---------------------------------------------------
            unset(
                $candles,
                $setup,
                $meta,
                $eval,
                $tr,
                $py,
                $allPrices,
                $details
            );

            if (($summary['total'] % 100) === 0) {
                gc_collect_cycles();
            }
        }

        $pdfRes->free();

        // -------------------------------------------------------
        // FINAL SUMMARY PAGE.
        // -------------------------------------------------------
        $pdf->addPage();

        $pdf->text(
            36,
            555,
            'FINAL EVALUATION SUMMARY',
            18
        );

        $pdf->text(
            36,
            535,
            "Range: {$startDate} to {$endDate} IST",
            10
        );

        $summaryLines = [
            'Total trades: '.$summary['total'],
            'Calculated WIN: '.$summary['win'],
            'Calculated LOSS: '.$summary['loss'],
            'Calculated PENDING: '.$summary['pending'],
            'Setup not formed: '.$summary['setup_not_formed'],
            'Invalid resolution window: '.$summary['invalid_window'],
            'Invalid setup: '.$summary['skipped_invalid_setup'],
            'Errors / missing CSV: '.$summary['error'],
            'Trade detail pages: '.$tradePageCount,
        ];

        $y = 485;

        foreach ($summaryLines as $line) {
            $pdf->text(55,$y,$line,12);
            $y -= 24;
        }

        $pdf->text(
            36,
            235,
            'READ-ONLY / MEMORY-SAFE REPORT',
            11
        );

        $pdf->text(
            36,
            215,
            'No database records were inserted, updated, deleted, or created by combined_pdf mode.',
            9
        );

        $pdf->text(
            36,
            198,
            'PDF pages were streamed to a temporary disk file while processing trades one at a time.',
            9
        );

        // -------------------------------------------------------
        // FINISH WITHOUT BUILDING A GIANT $pdfData STRING.
        // -------------------------------------------------------
        $pdfPath = $pdf->finish();

        if (!file_exists($pdfPath)) {
            throw new RuntimeException(
                'Combined PDF temporary file was not created.'
            );
        }

        clearstatcache(true, $pdfPath);

        $pdfSize = filesize($pdfPath);

        if ($pdfSize === false) {
            throw new RuntimeException(
                'Unable to determine combined PDF size.'
            );
        }

        $conn->close();

        // Prevent PHP output buffering from retaining the PDF.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: application/pdf');
        header(
            'Content-Disposition: inline; filename="historical_combined_report_'.
            $startDate.'_to_'.$endDate.'.pdf"'
        );
        header('Content-Length: '.$pdfSize);
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');

        $stream = fopen($pdfPath,'rb');

        if (!$stream) {
            $pdf->deleteTempFile();
            http_response_code(500);
            echo 'Unable to open generated PDF.';
            exit;
        }

        fpassthru($stream);
        fclose($stream);

        // Delete the temporary file after it has been sent.
        $pdf->deleteTempFile();

        exit;

    } catch (Throwable $e) {

        if (isset($pdfRes) && $pdfRes instanceof mysqli_result) {
            @$pdfRes->free();
        }

        if (isset($conn) && $conn instanceof mysqli) {
            @$conn->close();
        }

        if (isset($pdf) && $pdf instanceof HistoricalPdfWriter) {
            @$pdf->deleteTempFile();
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: text/plain; charset=UTF-8', true, 500);

        echo "Combined PDF generation failed.\n";
        echo "Error: ".$e->getMessage()."\n";

        exit;
    }
}

// -------------------------------------------------------
// UPSERT — UNCHANGED
// NOTE: price_target is intentionally NOT updated here.
//       Stored target is kept for audit; only trade_result
//       and win_loss details are written.
// -------------------------------------------------------
$saveStmt = $conn->prepare("
    INSERT INTO trade_outcome_details (raw_trade_id, pair_name, trade_result, signal_evaluation, win_loss_price)
    VALUES (?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE
        trade_result   = VALUES(trade_result),
        signal_evaluation  = VALUES(signal_evaluation),
        win_loss_price = VALUES(win_loss_price)
");

$resultFilter = $forceReval
    ? ""
    : "AND (p.trade_result = 'pending' OR p.trade_result IS NULL OR p.trade_result = 'recovered')";

// -------------------------------------------------------
// OUTPUT HEADER
// -------------------------------------------------------
echo '<pre>';
echo "====================================================\n";
echo " HISTORICAL EVALUATOR v2: {$startDate} → {$endDate}\n";
echo " Batch size  : {$batchSize} | after_id: {$afterId}\n";
echo " Force reval : " . ($forceReval ? "YES" : "NO") . "\n";
echo " Debug mode  : " . ($debugMode  ? "YES (dry-run — NO DB writes)" : "NO") . "\n";
echo " News loaded : " . count($newsEvents) . " events\n";
echo "====================================================\n\n";

$counts = [
    'win'                   => 0,
    'loss'                  => 0,
    'setup_not_formed'      => 0,
    'pending'               => 0,
    'invalid_window'        => 0,   // win/loss but resolution outside valid IST session
    'skipped_time_window'   => 0,   // signal outside 12:30–21:30 IST (no DB write)
    'skipped_invalid_setup' => 0,   // C1/C2/C3 don't match direction (no DB write)
    'error'                 => 0,   // CSV missing or no candles in window
];
$processed = 0;
$lastId    = $afterId;
$batch     = 0;

// -------------------------------------------------------
// MAIN LOOP
// -------------------------------------------------------
do {
    // ---- SQL: add all 20 OHLC columns; alias stored target; keep created_at for audit ----
    $sql = "
        SELECT p.raw_trade_id,
               p.pair_name,
               p.price_target              AS stored_target,
               p.trade_direction,
               p.signal_generation_ist,
               (TIMESTAMPDIFF(SECOND,'1970-01-01 00:00:00',r.signal_generation_ist)-19800) AS created_at_unixtime,
               r.O1, r.H1, r.L1, r.C1,
               r.O2, r.H2, r.L2, r.C2,
               r.O3, r.H3, r.L3, r.C3,
               r.O4, r.H4, r.L4, r.C4,
               r.O5, r.H5, r.L5, r.C5
        FROM   prediction_trade_data p
        INNER JOIN raw_trade_data r ON p.raw_trade_id = r.id
        WHERE  p.signal_generation_ist >= '{$startDate} 00:00:00'
        AND    p.signal_generation_ist <= '{$endDate} 23:59:59'
        AND    p.raw_trade_id > {$lastId}
        {$resultFilter}
        ORDER BY p.raw_trade_id ASC
        LIMIT  {$batchSize}
    ";

    $result = $conn->query($sql);
    if (!$result) {
        echo "Query failed: " . $conn->error . "\n";
        break;
    }

    $fetched = $result->num_rows;
    if ($fetched === 0) break;

    $batch++;
    echo "--- Batch #{$batch} ({$fetched} records, cursor: {$lastId}) ---\n";

    while ($trade = $result->fetch_assoc()) {
        $pair          = $trade['pair_name'];
        $lastAlertTime = $trade['signal_generation_ist'];  // IST datetime string
        $direction     = $trade['trade_direction'];  // 'UP' or 'DOWN'
        $storedTarget  = (float)$trade['stored_target'];
        $lastId        = (int)$trade['raw_trade_id'];
        $createdAtUnix = (int)$trade['created_at_unixtime'];

        // ---- Signal timestamp — authoritative source: signal_generation_ist (IST) ----
        // signal_generation_ist was stored by recover_historical.php as:
        //   $candle['dt']->format('Y-m-d H:i:s')  where $candle['dt'] is in IST
        // So: new DateTime($lastAlertTime, $IST)->getTimestamp() gives the correct unix ts.
        $signalDt  = new DateTime($lastAlertTime, $IST);
        $signalTs  = $signalDt->getTimestamp();

        // Audit log: compare signal_generation_ist unix vs created_at unix (expect ≤ a few seconds diff)
        $tsDiff = abs($signalTs - $createdAtUnix);
        if ($debugMode && $tsDiff > 5) {
            echo "  ⚠ TS_DIFF [{$pair}] #{$lastId}: "
               . "signal_generation_ist-based={$signalTs}  created_at-based={$createdAtUnix}  diff={$tsDiff}s\n"
               . "    Using signal_generation_ist as authoritative signal timestamp.\n";
        }

        // ---- IST date of signal ----
        $signalDateIST = $signalDt->format('Y-m-d');

        // ----------------------------------------------------------------
        // GATE 1: Signal time validation — 12:30:00–21:30:00 IST (inclusive)
        // Skipped signals: no DB write, not counted in win/loss stats.
        // ----------------------------------------------------------------
        $sigSecs = istSecondsOfDay($signalDt);
        if ($sigSecs < SESSION_START_SECS || $sigSecs > SESSION_END_SECS) {
            $hhmiss = $signalDt->format('H:i:s');
            echo "  SKIP_TIME [{$pair}] #{$lastId} | {$lastAlertTime} → {$hhmiss} IST outside 12:30–21:30\n";
            $counts['skipped_time_window']++;
            $processed++;
            continue; // no DB write
        }

        // ----------------------------------------------------------------
        // Build 5-candle setup array from raw_trade_data OHLC columns.
        // Index 0 = C1 (oldest, candle i-4), Index 4 = C5 (alert candle i).
        // This matches the ordering in recover_historical.php:
        //   for ($j = 4; $j >= 0; $j--) { ohlc[] = allCandles[$i - $j]; }
        // ----------------------------------------------------------------
        $setupCandles = [
            ['O' => (float)$trade['O1'], 'H' => (float)$trade['H1'], 'L' => (float)$trade['L1'], 'C' => (float)$trade['C1']],
            ['O' => (float)$trade['O2'], 'H' => (float)$trade['H2'], 'L' => (float)$trade['L2'], 'C' => (float)$trade['C2']],
            ['O' => (float)$trade['O3'], 'H' => (float)$trade['H3'], 'L' => (float)$trade['L3'], 'C' => (float)$trade['C3']],
            ['O' => (float)$trade['O4'], 'H' => (float)$trade['H4'], 'L' => (float)$trade['L4'], 'C' => (float)$trade['C4']],
            ['O' => (float)$trade['O5'], 'H' => (float)$trade['H5'], 'L' => (float)$trade['L5'], 'C' => (float)$trade['C5']],
        ];

        // ----------------------------------------------------------------
        // Recalculate target — full spec decision tree.
        // NEVER uses stored prediction_trade_data.price_target for evaluation.
        // ----------------------------------------------------------------
$tMeta = calculateTarget(
    $setupCandles,
    $direction,
    $signalTs,
    is_array($newsEvents) ? $newsEvents : []
);

        // ---- GATE 2: Setup validity ----
        if (!$tMeta['valid']) {
            echo "  SKIP_SETUP [{$pair}] #{$lastId} | {$lastAlertTime} | {$tMeta['target_reason']}\n";
            if ($debugMode) {
                echo "  <button type=\"button\" onclick=\"window.open('?plot_id={$lastId}','_blank')\">📈 Plot / Verify Setup #{$lastId}</button>\n";
            }
            $counts['skipped_invalid_setup']++;
            $processed++;
            continue; // no DB write
        }

        $recalcTarget = (float)$tMeta['final_target'];

        // ---- Session end (21:30:00 IST on the signal's IST date) ----
        // Built from signal's IST date to avoid UTC-boundary errors (§18).
        $sessionEndDt = new DateTime($signalDateIST . ' 21:30:00', $IST);
        $sessionEndTs = $sessionEndDt->getTimestamp();

        // ---- Load CSV candles ----
        $csvPath = getHistoricalCsvPath($pair, $lastAlertTime);

        if (!file_exists($csvPath)) {
            echo "  ❌ [{$pair}] #{$lastId} — CSV not found: {$csvPath}\n";
            $counts['error']++;
            $processed++;
            continue;
        }

        $candles = fetchHistoricalCandles($csvPath, $signalTs, $sessionEndTs);

        if (empty($candles)) {
            echo "  ❌ [{$pair}] #{$lastId} — no candles in window\n";
            $counts['error']++;
            $processed++;
            continue;
        }

        // ---- Evaluate with RECALCULATED target ----
$eval = evaluatePatternTrade(
    $candles,
    $direction,
    $recalcTarget,
    $signalTs,
    $sessionEndTs,
    is_array($newsEvents) ? $newsEvents : []
);

        $resType        = $eval['result'];
        $winLossTimeIST = null;
        $winLossPrice   = null;

        // ----------------------------------------------------------------
        // GATE 3: Same-day resolution validation (§17, §18, §19)
        // A win or loss is only valid if:
        //   (a) resolution IST date == signal IST date, AND
        //   (b) resolution unix timestamp <= sessionEndTs (21:30 IST same day)
        // If either fails → mark 'invalid_window'; do NOT record as win/loss.
        // ----------------------------------------------------------------
        if (($resType === 'win' || $resType === 'loss') && isset($eval['time'])) {
            $resDt      = (new DateTime('@' . $eval['time']))->setTimezone($IST);
            $resDateIST = $resDt->format('Y-m-d');
            $resTs      = $resDt->getTimestamp();

            if ($resDateIST !== $signalDateIST) {
                echo "  ⚠ INVALID_WIN [{$pair}] #{$lastId}: resolution on {$resDateIST}"
                   . " (signal was {$signalDateIST}) → invalid_window\n";
                $resType = 'invalid_window';
            } elseif ($resTs > $sessionEndTs) {
                echo "  ⚠ INVALID_WIN [{$pair}] #{$lastId}: resolution at "
                   . $resDt->format('H:i:s') . " IST > 21:30:00 → invalid_window\n";
                $resType = 'invalid_window';
            } else {
                $winLossTimeIST = $resDt->format('Y-m-d H:i:s');
                $winLossPrice   = (float)$eval['price'];
            }
        }

        // ----------------------------------------------------------------
        // DEBUG output (dry-run; no DB writes when $debugMode = true)
        // ----------------------------------------------------------------
        if ($debugMode) {
            $sc = $setupCandles;
            echo "\n  ══ DEBUG #{$lastId} {$pair} ══════════════════════════════════\n";
            echo "  Signal IST       : {$lastAlertTime}\n";
            echo "  Signal Unix      : {$signalTs}  (source: signal_generation_ist)\n";
            echo "  created_at Unix  : {$createdAtUnix}  (diff: {$tsDiff}s)\n";
            echo "  Signal date IST  : {$signalDateIST}\n";
            echo "  Direction        : {$direction}\n";
            printf("  C1 O/H/L/C      : %.5f / %.5f / %.5f / %.5f\n",
                $sc[0]['O'], $sc[0]['H'], $sc[0]['L'], $sc[0]['C']);
            printf("  C2 O/H/L/C      : %.5f / %.5f / %.5f / %.5f\n",
                $sc[1]['O'], $sc[1]['H'], $sc[1]['L'], $sc[1]['C']);
            printf("  C3 O/H/L/C      : %.5f / %.5f / %.5f / %.5f\n",
                $sc[2]['O'], $sc[2]['H'], $sc[2]['L'], $sc[2]['C']);
            printf("  C4 O/H/L/C      : %.5f / %.5f / %.5f / %.5f\n",
                $sc[3]['O'], $sc[3]['H'], $sc[3]['L'], $sc[3]['C']);
            printf("  C5 O/H/L/C      : %.5f / %.5f / %.5f / %.5f\n",
                $sc[4]['O'], $sc[4]['H'], $sc[4]['L'], $sc[4]['C']);
            printf("  C3 midpoint     : %.5f\n", $tMeta['c3_midpoint']);
            echo "  Pullback        : {$tMeta['pullback_strength']}\n";
            printf("  Stored target   : %.5f\n", $storedTarget);
            printf("  Recalc target   : %.5f  (diff: %.5f)\n",
                $recalcTarget, abs($recalcTarget - $storedTarget));
            echo "  Target reason   : {$tMeta['target_reason']}\n";
            if ($tMeta['c3_midpoint'] !== null) {
                $midTouched = ($direction === 'UP')
                    ? ($sc[3]['H'] >= $tMeta['c3_midpoint'] || $sc[4]['H'] >= $tMeta['c3_midpoint'])
                    : ($sc[3]['L'] <= $tMeta['c3_midpoint'] || $sc[4]['L'] <= $tMeta['c3_midpoint']);
                echo "  C3 50% touched  : " . ($midTouched ? "YES (STRONG)" : "NO (WEAK)") . "\n";
            }
            echo "  <button type=\"button\" onclick=\"window.open('?plot_id={$lastId}','_blank')\">📈 Plot / Verify Setup #{$lastId}</button>\n";

            if ($tMeta['news_found']) {
                echo "  News (qualifying): Impact {$tMeta['news_impact']} @ {$tMeta['news_time_ist']} IST\n";
            } else {
                echo "  News (qualifying): none within 10min\n";
            }
            if ($tMeta['avg_size'] !== null) {
                printf("  Avg candle range: %.5f\n", $tMeta['avg_size']);
                printf("  C3 wick size    : %.5f\n", $tMeta['wick_size']);
                printf("  Wick 15%% thresh : %.5f\n", $tMeta['avg_size'] * 0.15);
                echo "  Wick prominent  : " . ($tMeta['wick_prominent'] ? 'YES' : 'NO') . "\n";
            }
            echo "  Outcome         : " . strtoupper($resType);
            if ($winLossTimeIST) echo " @ {$winLossTimeIST} IST";
            echo "\n";
            echo "  Eval reason     : {$eval['reason']}\n";
            echo "  (DRY-RUN: no DB writes)\n";
            echo "  ═══════════════════════════════════════════════════════\n\n";
        }

        // ----------------------------------------------------------------
        // DATABASE WRITES — skipped entirely in debug mode.
        // IMPORTANT: prediction_trade_data.price_target is NOT updated.
        // Only trade_result (prediction_trade_data) and
        // trade_outcome_details are written.
        // ----------------------------------------------------------------
        if (!$debugMode) {
            $saveStmt->bind_param('isssd', $lastId, $pair, $resType, $winLossTimeIST, $winLossPrice);
            $saveStmt->execute();

            // signal_evaluation = IST time the result was decided (win/loss candle), else the alert time — never NOW()
            $evalIST = $winLossTimeIST ?? $lastAlertTime;
            $conn->query(
                "UPDATE prediction_trade_data
                 SET    trade_result = '{$resType}', signal_evaluation = '{$evalIST}'
                 WHERE  raw_trade_id = {$lastId}"
            );
        }

        $counts[$resType] = ($counts[$resType] ?? 0) + 1;
        $processed++;

        // One-line summary per trade (always shown, even in debug mode)
        $tgtDiff = number_format(abs($recalcTarget - $storedTarget), 5);
        echo "  {$pair} | #{$lastId} | {$direction} | {$lastAlertTime}"
           . " | {$tMeta['pullback_strength']}"
           . " | {$storedTarget}→{$recalcTarget} (Δ{$tgtDiff})"
           . " | {$tMeta['target_reason']}"
           . " → " . strtoupper($resType)
           . ($winLossTimeIST ? " @ {$winLossTimeIST}" : '')
           . " | {$eval['reason']}\n";

        unset($candles);

        if ($processed % 50 === 0) {
            if (ob_get_level()) ob_flush();
            flush();
        }
    }

    $result->free();

} while ($fetched === $batchSize);

$saveStmt->close();
$conn->close();

echo "\n====================================================\n";
echo " COMPLETE — {$processed} records | {$batch} batch(es)\n";
echo "----------------------------------------------------\n";
echo " Win                  : {$counts['win']}\n";
echo " Loss                 : {$counts['loss']}\n";
echo " Setup not formed     : {$counts['setup_not_formed']}\n";
echo " Pending              : " . ($counts['pending'] ?? 0) . "\n";
echo " Invalid res. window  : {$counts['invalid_window']}\n";
echo " Skipped (time gate)  : {$counts['skipped_time_window']}\n";
echo " Skipped (bad setup)  : {$counts['skipped_invalid_setup']}\n";
echo " Errors (no CSV)      : {$counts['error']}\n";
echo "====================================================\n";
echo "\n✅ All done. Last processed raw_trade_id: {$lastId}\n";
if ($debugMode) {
    echo "\n⚠  DEBUG MODE: nothing was written to the database.\n";
}
echo '</pre>';
?>

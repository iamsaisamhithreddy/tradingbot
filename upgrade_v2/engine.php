<?php
// =============================================================================
// UPGRADE V2 — ENGINE: one day of one pair -> list of signals with outcomes.
// No DB, no network.
// =============================================================================
require_once __DIR__ . '/core.php';

// Returns ['signals'=>[...], 'rejected'=>[reason=>count], 'alerts'=>int]
function scan_day(array $cfg, string $pair, string $date, array $candles, array $news, bool $dayComplete = true): array
{
    $ist = new DateTimeZone('Asia/Kolkata');
    $sessionEnd = (new DateTime("{$date} {$cfg['session_end']}", $ist))->getTimestamp();
    $res = ['signals' => [], 'rejected' => [], 'alerts' => 0];
    $rej = function (string $r) use (&$res) {
        $r = preg_replace('/ in C\d$/', '', $r);
        $res['rejected'][$r] = ($res['rejected'][$r] ?? 0) + 1;
    };

    for ($i = 4, $n = count($candles); $i < $n; $i++) {
        $alert = $candles[$i]['alert'];
        if ($alert !== 1 && $alert !== -1) continue;
        $res['alerts']++;

        $istStr = $candles[$i]['ist'] ?? (new DateTime('@' . $candles[$i]['time']))->setTimezone($ist)->format('Y-m-d H:i:s');
        $hi = (int)str_replace(':', '', substr($istStr, 11, 5));          // IST HHMM
        if ($hi < $cfg['signal_from'] || $hi > $cfg['signal_to']) { $rej('outside signal window'); continue; }

        if ($candles[$i]['time'] - $candles[$i - 4]['time'] !== 1200) { $rej('gap in 5 candles'); continue; }

        $ohlc = [];
        for ($j = 4; $j >= 0; $j--) {
            $c = $candles[$i - $j];
            $ohlc[] = ['O' => $c['open'], 'H' => $c['high'], 'L' => $c['low'], 'C' => $c['close']];
        }

        $v = validate_setup($ohlc);
        if (!$v['ok']) { $rej($v['reason']); continue; }

        $t = calculate_target($ohlc);
        if ($t === null) { $rej('no target'); continue; }

        $ev = evaluate_trade($candles, $v['direction'], $t['target'], $candles[$i]['time'], $sessionEnd, $news, $dayComplete, $t['mid']);

        $res['signals'][] = [
            'pair' => $pair, 'alert_time' => $candles[$i]['time'], 'ohlc' => $ohlc,
            'direction' => $v['direction'], 'csv_alert_agrees' => ($alert === 1) === ($v['direction'] === 'UP'),
            'target' => $t['target'], 'case' => $t['case'], 'eval' => $ev,
            'reason' => build_reason($t, $v['direction'], $ev),
        ];
    }
    return $res;
}

// EXACT values written to the DB for one signal (single source of truth: backfill.php inserts these,
// db_preview.php only displays them). Every timestamp is the HISTORICAL IST time of that trading day
// - never "now". signal_evaluation = the moment the result was decided:
//   win/loss            -> trade/MTG candle (same value as trade_outcome_details.signal_evaluation)
//   streak interrupted  -> the invalidating candle
//   level broken too fast -> the break candle
//   never broken / no valid streak -> session end (21:30 IST) of that day
//   pending (live day)  -> alert candle
function db_values(array $cfg, array $s, string $date): array
{
    $ist = new DateTimeZone('Asia/Kolkata');
    $fmt = fn(int $ts) => (new DateTime('@' . $ts))->setTimezone($ist)->format('Y-m-d H:i:s');
    $ev  = $s['eval'];

    if (isset($ev['time']))                { $resTs = $ev['time'];        $src = 'resolving candle'; }
    elseif (isset($ev['result_time']))     { $resTs = $ev['result_time']; $src = 'break candle'; }
    elseif ($ev['result'] === 'pending')   { $resTs = $s['alert_time'];   $src = 'alert candle (pending)'; }
    else { $resTs = (new DateTime("{$date} {$cfg['session_end']}", $ist))->getTimestamp(); $src = 'session end'; }

    $out = [
        'prediction' => [
            'pair_name'       => $s['pair'],
            'price_target'    => $s['target'],
            'trade_direction' => $s['direction'],
            'sent_status'     => 1,
            'trade_result'    => $ev['result'],
            'reason'          => $s['reason'],
            'signal_generation_ist' => $fmt($s['alert_time']),     // was last_alert_time
            'signal_evaluation'     => $fmt($resTs),               // was updated_at
        ],
        'signal_evaluation_source' => $src,
        'raw_signal_generation_ist' => $fmt($s['alert_time']),     // raw_trade_data.signal_generation_ist (was created_at, UTC) -> now IST
        'outcome'             => null,
    ];
    if ($ev['result'] === 'win' || $ev['result'] === 'loss') {
        // win_type: 'Direct' (1st trade candle won) | 'MTG1' (2nd candle won) | NULL for a loss
        $winType = $ev['result'] === 'win' ? (strpos($ev['reason'], 'MTG1') !== false ? 'MTG1' : 'Direct') : null;
        $out['outcome'] = ['trade_result' => $ev['result'], 'win_type' => $winType, 'signal_evaluation' => $fmt($ev['time']), 'win_loss_price' => $ev['price']];   // signal_evaluation was win_loss_time
    }
    return $out;
}

// Text stored in prediction_trade_data.reason for every outcome (win / loss / setup_not_formed / pending)
function build_reason(array $t, string $direction, array $ev): string
{
    $txt = "{$direction} {$t['case']} target=" . rtrim(rtrim(number_format($t['target'], 5, '.', ''), '0'), '.') . " | {$ev['result']}: {$ev['reason']}";
    if (isset($ev['time'])) $txt .= ' @' . (new DateTime('@' . $ev['time']))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('H:i');
    return $txt;
}

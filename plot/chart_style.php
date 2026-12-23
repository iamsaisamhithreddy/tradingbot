<?php
/**
 * chart_style.php - ONE chart style for every PNG / PDF chart of plot/ and plot/trail/.
 * ---------------------------------------------------------------------------------
 * plotRenderStrategyChart() draws a trade the same way as upgrade_v2/after_break.php:
 *
 *   * white background, green / red candles (doji = grey)
 *   * C1..C5 under the 5 setup candles, amber triangle on the signal candle (C5)
 *   * blue "target" line and purple dashed "C3 50%" line (labels never overlap)
 *   * S1..Sn under the breakout streak, then #n under every later candle
 *     (counted from the first streak candle), with WIN / lose under each candle
 *     after the streak = "would a bet in the trade direction on that candle have won"
 *   * blue band + "TRADE" = trade candle, orange band + "MTG1" = MTG1 candle
 *   * news events (N1 / N2 / N3) as dashed orange lines, time axis in IST
 *
 * Used by chart_generator.php (both folders) through generateTradeChartGD().
 * Returns true when the chart was written, null when it cannot be drawn
 * (then the caller falls back to its old renderer).
 */

function plotStyleI($v): int { return (int)round((float)$v); }

function plotRenderStrategyChart(array $candles, array $tr, int $alertTs, ?int $evalTs, ?string $savePath)
{
    global $conn, $istTimezone;
    if (!function_exists('imagecreatetruecolor')) return null;
    $ist = ($istTimezone instanceof DateTimeZone) ? $istTimezone : new DateTimeZone('Asia/Kolkata');

    // ---- clean candle list: sorted, one candle per timestamp
    $byT = [];
    foreach ($candles as $c) {
        if (!isset($c['time'], $c['open'], $c['high'], $c['low'], $c['close'])) continue;
        $byT[(int)$c['time']] = ['time' => (int)$c['time'], 'open' => (float)$c['open'], 'high' => (float)$c['high'], 'low' => (float)$c['low'], 'close' => (float)$c['close']];
    }
    ksort($byT);
    $cd = array_values($byT);
    $n = count($cd);
    if ($n < 6) return null;

    $findIdx = function (?int $ts) use ($cd, $n) {
        if ($ts === null) return null;
        for ($i = 0; $i < $n; $i++) if ($ts >= $cd[$i]['time'] && $ts < $cd[$i]['time'] + 300) return $i;
        return null;
    };
    $ai = $findIdx($alertTs);
    if ($ai === null || $ai < 4) return null;                       // signal candle (= C5) must be in the data

    // ---- trade facts
    $isUp   = strtoupper((string)($tr['trade_direction'] ?? '')) === 'UP';
    $res    = strtolower((string)($tr['trade_result'] ?? ''));
    $wt     = strtolower((string)($tr['win_type'] ?? ''));
    if ($res === 'win' && $wt === '') $wt = stripos((string)($tr['reason'] ?? ''), 'MTG1') !== false ? 'mtg1' : 'direct';
    $target = (float)($tr['price_target'] ?? 0);
    $evIdx  = $findIdx($evalTs);

    $tradeIdx = null;
    if (($res === 'win' || $res === 'loss') && $evIdx !== null) {
        $tradeIdx = ($res === 'win' && $wt === 'direct') ? $evIdx : $evIdx - 1;
        if ($tradeIdx <= $ai) $tradeIdx = null;
    }
    $isStreakC = function (array $c) use ($isUp) { return $isUp ? $c['close'] < $c['open'] : $c['close'] > $c['open']; };
    $isWinC    = function (array $c) use ($isUp) { return $isUp ? $c['close'] > $c['open'] : $c['close'] < $c['open']; };
    $streakStart = null;
    if ($tradeIdx !== null) {
        $j = $tradeIdx - 1;
        while ($j > $ai && $isStreakC($cd[$j])) $j--;
        $streakStart = $j + 1;
        if ($streakStart >= $tradeIdx) $streakStart = null;         // no streak found (data issue) -> no numbering
    }

    // C3 = signal candle - 2 ; its 50% level
    $c3 = $cd[$ai - 2];
    $mid = ($c3['high'] + $c3['low']) / 2;

    // ---- visible window: 7 candles before the signal .. 9 after the trade candle
    $from = max(0, $ai - 7);
    $endRef = $tradeIdx ?? ($evIdx ?? $ai + 20);
    $to = min($n - 1, $endRef + 9);
    $view = array_slice($cd, $from, $to - $from + 1);
    $nv = count($view);

    $hi = -INF; $lo = INF;
    foreach ($view as $c) { $hi = max($hi, $c['high']); $lo = min($lo, $c['low']); }
    if ($target > 0) { $hi = max($hi, $target); $lo = min($lo, $target); }
    $hi = max($hi, $mid); $lo = min($lo, $mid);
    $pad = ($hi - $lo) * 0.08; if ($pad <= 0) $pad = 0.0001;
    $hi += $pad; $lo -= $pad;

    // ---- canvas (1200 x 670 keeps the 1.8 ratio the PDFs expect)
    $W = 1200; $H = 670;
    $L = 78; $R = $W - 92; $T = 58; $B = 536;                       // plot box
    $im = imagecreatetruecolor($W, $H);
    $col = function ($r, $g, $b) use ($im) { return imagecolorallocate($im, $r, $g, $b); };
    $white = $col(255, 255, 255); $frame = $col(221, 221, 221); $grid = $col(238, 238, 238);
    $txt = $col(102, 102, 102); $dark = $col(34, 34, 34); $up = $col(10, 154, 123); $dn = $col(229, 56, 74);
    $doji = $col(136, 136, 136); $blue = $col(21, 101, 192); $purple = $col(142, 36, 170); $amber = $col(249, 168, 37);
    $orange = $col(230, 81, 0); $win = $col(46, 125, 50); $lose = $col(198, 40, 40); $news = $col(239, 108, 0);
    $bandT = $col(222, 235, 255); $bandM = $col(255, 240, 214);
    imagefilledrectangle($im, 0, 0, $W - 1, $H - 1, $white);

    $step = ($R - $L) / max(1, $nv);
    $bw = max(3, $step * 0.6);
    $xOf = function ($p) use ($L, $step) { return $L + $p * $step + $step / 2; };
    $yOf = function ($pr) use ($T, $B, $hi, $lo) { return $T + ($hi - $pr) / ($hi - $lo) * ($B - $T); };
    $dec = $target > 0 && $target < 10 ? 5 : 3;
    $txtC = function ($font, $x, $y, $s, $c) use ($im) { imagestring($im, $font, plotStyleI($x - strlen($s) * imagefontwidth($font) / 2), plotStyleI($y), $s, $c); };

    // ---- title line
    $pair = (string)($tr['pair_name'] ?? '');
    $sigIst = (new DateTime('@' . $cd[$ai]['time']))->setTimezone($ist)->format('Y-m-d H:i');
    $title = $pair . '   signal ' . $sigIst . ' IST   ' . ($isUp ? 'BUY (UP)' : 'SELL (DOWN)') . '   #' . (int)($tr['raw_trade_id'] ?? 0);
    imagestring($im, 5, 16, 14, $title, $dark);
    if ($res === 'win')      { $rt = 'WIN (' . ($wt === 'mtg1' ? 'MTG1' : 'Direct') . ')'; $rc = $win; }
    elseif ($res === 'loss') { $rt = 'LOSS'; $rc = $lose; }
    elseif ($res !== '')     { $rt = strtoupper(str_replace('_', ' ', $res)); $rc = $doji; }
    else                     { $rt = 'PENDING'; $rc = $doji; }
    imagestring($im, 5, $W - 16 - strlen($rt) * imagefontwidth(5), 14, $rt, $rc);

    // ---- trade / MTG1 bands (behind everything else)
    $posOf = function ($i) use ($from) { return $i - $from; };
    if ($tradeIdx !== null && $tradeIdx >= $from && $tradeIdx <= $to) {
        $x = $xOf($posOf($tradeIdx));
        imagefilledrectangle($im, plotStyleI($x - $step / 2), $T, plotStyleI($x + $step / 2), $B, $bandT);
        if ($wt !== 'direct' && $tradeIdx + 1 <= $to) {
            $x2 = $xOf($posOf($tradeIdx + 1));
            imagefilledrectangle($im, plotStyleI($x2 - $step / 2), $T, plotStyleI($x2 + $step / 2), $B, $bandM);
        }
    }

    // ---- frame + price grid
    imagerectangle($im, $L - 8, $T - 8, $R + 8, $B + 4, $frame);
    for ($g = 0; $g <= 4; $g++) {
        $p = $lo + ($hi - $lo) * $g / 4; $yy = plotStyleI($yOf($p));
        imageline($im, $L, $yy, $R, $yy, $grid);
        $s = number_format($p, $dec);
        imagestring($im, 2, $L - 12 - strlen($s) * imagefontwidth(2), $yy - 7, $s, $txt);
    }

    // ---- news (dashed vertical lines, N1/N2/N3 at the top)
    if (isset($conn) && $conn && function_exists('getNearbyEconomicEvents')) {
        $t0 = $view[0]['time']; $t1 = $view[$nv - 1]['time'] + 300;
        $evs = getNearbyEconomicEvents($conn, $ist, intdiv($t0 + $t1, 2), (int)ceil(($t1 - $t0) / 120) + 1);
        $nRow = [];
        foreach ($evs as $e) {
            if (empty($e['timestamp'])) continue;
            foreach ($view as $p => $c) {
                if ($e['timestamp'] >= $c['time'] && $e['timestamp'] < $c['time'] + 300) {
                    $x = plotStyleI($xOf($p));
                    for ($y = $T; $y < $B; $y += 8) imageline($im, $x, $y, $x, min($y + 4, $B), $news);
                    $r = 0; while (isset($nRow[$r]) && $nRow[$r] > $x - 14) $r++; $nRow[$r] = $x;
                    $txtC(3, $x, $T + 14 + $r * 13, 'N' . (int)$e['impact'], $news);
                    break;
                }
            }
        }
    }

    // ---- target + C3 50% lines, labels spread so they never overlap
    $levels = [];
    if ($target > 0) $levels[] = ['p' => $target, 'c' => $blue, 'dash' => false, 'l' => 'target'];
    $levels[] = ['p' => $mid, 'c' => $purple, 'dash' => true, 'l' => 'C3 50%'];
    foreach ($levels as &$lv) $lv['y'] = $yOf($lv['p']);
    unset($lv);
    usort($levels, function ($a, $b) { return $a['y'] <=> $b['y']; });
    $prevY = -INF;
    foreach ($levels as $lv) {
        $yy = plotStyleI($lv['y']); $ly = max($yy, $prevY + 15); $prevY = $ly;
        imagesetthickness($im, 2);
        if ($lv['dash']) { for ($x = $L; $x < $R; $x += 10) imageline($im, $x, $yy, min($x + 5, $R), $yy, $lv['c']); }
        else imageline($im, $L, $yy, $R, $yy, $lv['c']);
        imagesetthickness($im, 1);
        if (abs($ly - $yy) > 1) imageline($im, $R, $yy, $R + 6, plotStyleI($ly), $lv['c']);
        imagestring($im, 3, $R + 10, plotStyleI($ly) - 7, $lv['l'], $lv['c']);
    }

    // ---- candles + label rows
    $compact = $step < 30;                          // narrow candles: smaller font, W / L instead of WIN / lose
    $lf = $compact ? 1 : 3;
    $rowC = $B + 12; $rowN = $B + 30; $rowW = $B + 48; $rowTag = $B + 66; $rowTime = $B + 88;
    $stride = max(3, (int)(ceil(44 / $step / 3) * 3));
    foreach ($view as $p => $c) {
        $i = $from + $p; $x = $xOf($p);
        $isDoji = abs($c['close'] - $c['open']) < 1e-9;
        $cc = $isDoji ? $doji : ($c['close'] > $c['open'] ? $up : $dn);
        imageline($im, plotStyleI($x), plotStyleI($yOf($c['high'])), plotStyleI($x), plotStyleI($yOf($c['low'])), $cc);
        $top = $yOf(max($c['open'], $c['close'])); $bot = $yOf(min($c['open'], $c['close']));
        if ($bot - $top < 1) $bot = $top + 1;
        imagefilledrectangle($im, plotStyleI($x - $bw / 2), plotStyleI($top), plotStyleI($x + $bw / 2), plotStyleI($bot), $cc);

        if ($i === $ai) {
            $pts = [plotStyleI($x - 6), $T - 4, plotStyleI($x + 6), $T - 4, plotStyleI($x), $T + 7];
            if (PHP_VERSION_ID >= 80000) imagefilledpolygon($im, $pts, $amber);      // 4-argument form is deprecated in PHP 8.1
            else imagefilledpolygon($im, $pts, 3, $amber);
        }

        $k = $i - ($ai - 4);
        if ($k >= 0 && $k <= 4) $txtC($lf, $x, $rowC, 'C' . ($k + 1), $dark);

        if ($streakStart !== null && $i >= $streakStart) {
            $num = $i - $streakStart + 1;
            $isTradeCandle = $i === $tradeIdx || ($wt !== 'direct' && $i === $tradeIdx + 1);
            $txtC($lf, $x, $rowN, ($i < $tradeIdx ? 'S' : '#') . $num, $isTradeCandle ? $orange : $blue);
            if ($i >= $tradeIdx) {
                $w = $isWinC($c);
                $txtC($lf, $x, $rowW, $compact ? ($w ? 'W' : 'L') : ($w ? 'WIN' : 'lose'), $w ? $win : $lose);
            }
        }
        if ($tradeIdx !== null && $i === $tradeIdx) $txtC($lf, $x, $rowTag, $compact ? 'T' : 'TRADE', $blue);
        if ($tradeIdx !== null && $wt !== 'direct' && $i === $tradeIdx + 1) $txtC($lf, $x, $rowTag, $compact ? 'M' : 'MTG1', $orange);
        if ($tradeIdx === null && $evIdx !== null && $i === $evIdx) $txtC($lf, $x, $rowTag, 'END', $doji);

        if ($p % $stride === 0) $txtC(2, $x, $rowTime, (new DateTime('@' . $c['time']))->setTimezone($ist)->format('H:i'), $txt);
    }

    // ---- legend
    $legend = 'C1-C5 setup | S = breakout streak | #n = candle count from first streak candle | WIN/lose = bet in trade direction on that candle | blue = TRADE, orange = MTG1';
    imagestring($im, 2, 16, $H - 22, $legend, $txt);

    if ($savePath) { $ok = imagepng($im, $savePath); }
    else { if (!headers_sent()) header('Content-Type: image/png'); $ok = imagepng($im); }
    if (PHP_VERSION_ID < 80000) imagedestroy($im);                       // PHP 8+ frees the image itself (imagedestroy is deprecated in 8.5)
    return $ok ? true : null;
}

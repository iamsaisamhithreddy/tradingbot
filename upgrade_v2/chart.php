<?php
// =============================================================================
// UPGRADE V2 — inline SVG candlestick chart for one signal (no libraries)
// Shows: C1..C5 labels, C3 midpoint, price target, entry-50% level, first break
// candle (B), result candle, news events, session end.
// =============================================================================
function render_signal_chart(array $s, array $candles, array $news, int $sessionEnd): string
{
    $alertIdx = -1;
    foreach ($candles as $i => $c) if ($c['time'] === $s['alert_time']) { $alertIdx = $i; break; }
    if ($alertIdx < 4) return '';

    $isUp   = $s['direction'] === 'UP';
    $target = $s['target'];
    $ev     = $s['eval'];

    // window: 6 candles before the signal ... up to (decisive candle or first break) + 3, capped at session end + 2
    $from = max(0, $alertIdx - 6);
    $resIdx = null;
    if (isset($ev['time'])) foreach ($candles as $i => $c) if ($c['time'] === $ev['time']) { $resIdx = $i; break; }
    $firstBreak = null;
    for ($i = $alertIdx; $i < count($candles) && $candles[$i]['time'] <= $sessionEnd; $i++) {
        if ($isUp ? $candles[$i]['close'] < $target : $candles[$i]['close'] > $target) { $firstBreak = $i; break; }
    }
    $last = max($resIdx ?? 0, $firstBreak ?? 0);
    $to = min(count($candles) - 1, $last > 0 ? $last + 3 : $alertIdx + 25);
    foreach ($candles as $i => $c) if ($c['time'] > $sessionEnd + 600) { $to = min($to, $i - 1); break; }
    $view = array_slice($candles, $from, $to - $from + 1, true);

    // first break candle (close beyond target) on/after alert (inside the view)
    $breakIdx = null;
    foreach ($view as $i => $c) {
        if ($i >= $alertIdx && ($isUp ? $c['close'] < $target : $c['close'] > $target)) { $breakIdx = $i; break; }
    }

    $o3 = $s['ohlc'][2];
    $mid = $isUp ? $o3['H'] - ($o3['H'] - $o3['L']) / 2 : $o3['L'] + ($o3['H'] - $o3['L']) / 2;

    $hi = max(array_map(fn($c) => $c['high'], $view)); $lo = min(array_map(fn($c) => $c['low'], $view));
    $hi = max($hi, $target, $mid); $lo = min($lo, $target, $mid);
    $pad = ($hi - $lo) * 0.08 ?: 0.0001; $hi += $pad; $lo -= $pad;

    $W = 980; $H0 = 340; $L = 60; $R = 70; $T = 18;
    $n = count($view); $step = ($W - $L - $R) / max($n, 1); $bw = max(3, $step * 0.6);
    $x = fn($pos) => $L + $pos * $step + $step / 2;

    // ---- bottom labels (C1..C5, B, WIN/LOSS/INVALID): built first, then packed into rows
    // so none overlap. Narrow candles (long windows) collapse C1..C5 into one "C1-C5" tag.
    $compact = $step < 16;
    $lbls = []; $p = 0;
    foreach ($view as $i => $c) {
        $label = null; $lc = '#222';
        $k = $i - ($alertIdx - 4);
        if ($k >= 0 && $k <= 4) $label = $compact ? ($k === 2 ? 'C1-C5' : null) : 'C' . ($k + 1);
        if ($i === $breakIdx) { $label = ($label ? $label . '/' : '') . 'B'; $lc = '#1565c0'; }
        if ($i === $resIdx)   { $label = ($label ? $label . '/' : '') . ($ev['result'] === 'win' ? 'WIN' : ($ev['result'] === 'loss' ? 'LOSS' : 'INVALID')); $lc = $ev['result'] === 'win' ? '#2e7d32' : '#c62828'; }
        if ($label) $lbls[] = ['x' => $x($p), 't' => $label, 'c' => $lc, 'w' => strlen($label) * 7.2 + 6];
        $p++;
    }
    $rowEnd = [];
    foreach ($lbls as &$lb) {                       // greedy: first row whose last label ends left of this one
        for ($r = 0; ; $r++) {
            if (!isset($rowEnd[$r]) || $rowEnd[$r] <= $lb['x'] - $lb['w'] / 2) { $rowEnd[$r] = $lb['x'] + $lb['w'] / 2; $lb['r'] = $r; break; }
        }
    }
    unset($lb);
    $extra = (max(1, count($rowEnd)) - 1) * 13;     // grow the canvas, not squeeze the plot
    $H = $H0 + $extra; $B = 40 + $extra;
    $y = fn($p) => $T + ($hi - $p) / ($hi - $lo) * ($H - $T - $B);

    // ---- news tags at the top: stack downward when neighbours would collide
    $newsLbl = []; $nEnd = [];
    $alertPos = array_search($alertIdx, array_keys($view));     // alert triangle sits at the top of this column
    foreach ($news as $nw) {
        foreach (array_values($view) as $pp => $c) {
            if ($nw['time'] >= $c['time'] && $nw['time'] < $c['time'] + 300) {
                $t = 'N' . (int)$nw['impact']; $cx = $x($pp); $w = strlen($t) * 7.2 + 4;
                for ($r = 0; ; $r++) {
                    if (!isset($nEnd[$r]) || $nEnd[$r] <= $cx - $w / 2) { $nEnd[$r] = $cx + $w / 2; break; }
                }
                $dy = ($pp === $alertPos) ? 12 : 0;              // drop below the triangle instead of printing over it
                $newsLbl[] = ['x' => $cx, 't' => $t, 'r' => $r, 'dy' => $dy];
            }
        }
    }
    $dec = $target < 10 ? 5 : 3;
    $ist = new DateTimeZone('Asia/Kolkata');

    $o = "<svg viewBox=\"0 0 $W $H\" width=\"100%\" style=\"background:#fff;border:1px solid #ddd\" font-family=\"Arial\" font-size=\"11\">";

    // price gridlines
    for ($g = 0; $g <= 4; $g++) {
        $p = $lo + ($hi - $lo) * $g / 4; $yy = $y($p);
        $o .= "<line x1=\"$L\" x2=\"" . ($W - $R) . "\" y1=\"$yy\" y2=\"$yy\" stroke=\"#eee\"/><text x=\"" . ($L - 4) . "\" y=\"" . ($yy + 4) . "\" text-anchor=\"end\" fill=\"#666\">" . number_format($p, $dec) . "</text>";
    }

    // horizontal levels
    // lines are drawn at their true price; labels are spread vertically (min 14px apart)
    // so two close levels never print on top of each other.
    $levels = [
        ['p' => $target, 'col' => '#1565c0', 'dash' => '',    'label' => 'target'],
        ['p' => $mid,    'col' => '#8e24aa', 'dash' => '4,3', 'label' => 'C3 50%'],
    ];
    foreach ($levels as &$lv) $lv['y'] = $y($lv['p']);
    unset($lv);
    usort($levels, fn($a, $b) => $a['y'] <=> $b['y']);
    $gap = 14; $prevY = -INF;
    foreach ($levels as &$lv) { $lv['ly'] = max($lv['y'], $prevY + $gap); $prevY = $lv['ly']; }
    unset($lv);
    foreach ($levels as $lv) {
        $yy = $lv['y']; $ly = $lv['ly']; $col = $lv['col'];
        $o .= "<line x1=\"$L\" x2=\"" . ($W - $R) . "\" y1=\"$yy\" y2=\"$yy\" stroke=\"$col\" stroke-width=\"1.5\" stroke-dasharray=\"{$lv['dash']}\"/>";
        if (abs($ly - $yy) > 1) // small leader when the label was nudged
            $o .= "<line x1=\"" . ($W - $R) . "\" x2=\"" . ($W - $R + 4) . "\" y1=\"$yy\" y2=\"$ly\" stroke=\"$col\"/>";
        $o .= "<text x=\"" . ($W - $R + 6) . "\" y=\"" . ($ly + 4) . "\" fill=\"$col\" font-weight=\"bold\">{$lv['label']}</text>";
    }

    // news + session end
    foreach ($newsLbl as $nl) {
        $xx = $nl['x'];
        $o .= "<line x1=\"$xx\" x2=\"$xx\" y1=\"$T\" y2=\"" . ($H - $B) . "\" stroke=\"#ef6c00\" stroke-dasharray=\"3,3\"/><text x=\"$xx\" y=\"" . ($T + 9 + $nl['r'] * 11 + $nl['dy']) . "\" fill=\"#ef6c00\" text-anchor=\"middle\" font-weight=\"bold\">{$nl['t']}</text>";
    }

    // candles
    $stride = max(3, (int)(ceil(44 / $step / 3) * 3));   // time tick every N candles (multiple of 3 = 15 min), >= ~44px apart
    $p = 0;
    foreach ($view as $i => $c) {
        $xx = $x($p); $up = $c['close'] >= $c['open'];
        $col = abs($c['close'] - $c['open']) < 1e-9 ? '#888' : ($up ? '#0a9a7b' : '#e5384a');   // doji = grey (evaluator treats it as neutral)
        $top = $y(max($c['open'], $c['close'])); $bot = $y(min($c['open'], $c['close']));
        $o .= "<line x1=\"$xx\" x2=\"$xx\" y1=\"" . $y($c['high']) . "\" y2=\"" . $y($c['low']) . "\" stroke=\"$col\"/>"
            . "<rect x=\"" . ($xx - $bw / 2) . "\" y=\"$top\" width=\"$bw\" height=\"" . max(1, $bot - $top) . "\" fill=\"$col\"/>";

        if ($i === $alertIdx) $o .= "<polygon points=\"" . ($xx - 5) . "," . ($T + 2) . " " . ($xx + 5) . "," . ($T + 2) . " $xx," . ($T + 11) . "\" fill=\"#f9a825\"/>";

        if ($p % $stride === 0) $o .= "<text x=\"$xx\" y=\"" . ($H - 6) . "\" text-anchor=\"middle\" fill=\"#666\">" . (new DateTime('@' . $c['time']))->setTimezone($ist)->format('H:i') . "</text>";
        $p++;
    }
    foreach ($lbls as $lb)
        $o .= "<text x=\"" . $lb['x'] . "\" y=\"" . ($H - $B + 13 + $lb['r'] * 13) . "\" text-anchor=\"middle\" fill=\"{$lb['c']}\" font-weight=\"bold\">{$lb['t']}</text>";
    return $o . '</svg>';
}

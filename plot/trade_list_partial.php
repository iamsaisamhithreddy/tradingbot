<?php
/**
 * Sidebar trade list partial.
 * Expects in scope: $conn (mysqli), $utcTimezone, $istTimezone (DateTimeZone).
 * Echoes the list of <div class="trade-item"> rows, or a placeholder message if none are found.
 *
 * Server-side filters (GET, set by the filter form in trade_plotter_view.php):
 *   f_outcome  all | win | loss | direct | mtg1 | setup_not_formed
 *   f_pair     e.g. EURUSD
 *   f_from / f_to   YYYY-MM-DD (IST signal date)
 *   f_limit    100 | 300 | 1000 | 3000   (newest first)
 * "direct" / "mtg1" are wins split by trade_outcome_details.win_type.
 */

$fOutcome = strtolower((string)($_GET['f_outcome'] ?? 'all'));
$fPair    = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)($_GET['f_pair'] ?? '')));
$fFrom    = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['f_from'] ?? '')) ? $_GET['f_from'] : '';
$fTo      = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['f_to'] ?? '')) ? $_GET['f_to'] : '';
$fLimit   = in_array((int)($_GET['f_limit'] ?? 100), [100, 300, 1000, 3000], true) ? (int)$_GET['f_limit'] : 100;

$where = ["o.trade_result IN ('win', 'loss', 'setup_not_formed')"];
if ($fOutcome === 'win' || $fOutcome === 'loss' || $fOutcome === 'setup_not_formed') {
    $where[] = "o.trade_result = '" . $conn->real_escape_string($fOutcome) . "'";
} elseif ($fOutcome === 'direct') {
    $where[] = "o.trade_result = 'win' AND o.win_type = 'Direct'";
} elseif ($fOutcome === 'mtg1') {
    $where[] = "o.trade_result = 'win' AND o.win_type = 'MTG1'";
}
if ($fPair !== '') $where[] = "p.pair_name = '" . $conn->real_escape_string($fPair) . "'";
if ($fFrom !== '') $where[] = "p.signal_generation_ist >= '" . $conn->real_escape_string($fFrom) . " 00:00:00'";
if ($fTo !== '')   $where[] = "p.signal_generation_ist <= '" . $conn->real_escape_string($fTo) . " 23:59:59'";

$tradeSql = "SELECT p.raw_trade_id, p.pair_name, p.trade_direction, p.signal_generation_ist, o.trade_result, o.win_type
             FROM prediction_trade_data p
             INNER JOIN trade_outcome_details o ON p.raw_trade_id = o.raw_trade_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY p.raw_trade_id DESC
             LIMIT " . (int)$fLimit;
$tradeResult = $conn->query($tradeSql);

if ($tradeResult && $tradeResult->num_rows > 0) {
    echo "<div style='color: var(--text-secondary); font-size: 11px; padding: 0 4px 6px;'>Showing {$tradeResult->num_rows} trade(s), newest first (limit {$fLimit}).</div>";
    while ($row = $tradeResult->fetch_assoc()) {
        $direction = strtoupper($row['trade_direction']);
        $dirLabel = ($direction === 'UP') ? 'BUY' : 'SELL';
        $dirClass = ($direction === 'UP') ? 'direction-up' : 'direction-down';
        // signal_generation_ist is stored in IST for every row (no historical/live split any more)
        $alertStr = $row['signal_generation_ist'];
        $istAlertTime = (new DateTime($alertStr, $istTimezone))->format('d M Y H:i');

        $resultLabel = '';
        $resultStyle = '';
        $dataResult = 'pending';                       // used by the outcome pills in trade-plotter.js
        $winType = strtolower((string)($row['win_type'] ?? ''));   // 'direct' | 'mtg1' | ''
        if (!empty($row['trade_result'])) {
            $res = strtolower($row['trade_result']);
            $dataResult = $res;
            if ($res === 'win') {
                $wt = $winType === 'mtg1' ? ' (MTG1)' : ($winType === 'direct' ? ' (Direct)' : '');
                $resultLabel = ' | WIN' . $wt;
                $resultStyle = 'color: var(--accent-green); font-weight: 700; font-size: 11px;';
            } elseif ($res === 'loss') {
                $resultLabel = ' | LOSS';
                $resultStyle = 'color: var(--accent-red); font-weight: 700; font-size: 11px;';
            } elseif ($res === 'setup_not_formed') {
                $resultLabel = ' | SETUP N/A';
                $resultStyle = 'color: #f59e0b; font-weight: 700; font-size: 11px;';
            } else {
                $resultLabel = ' | PENDING';
                $resultStyle = 'color: var(--text-secondary); font-size: 11px;';
            }
        } else {
            $resultLabel = ' | PENDING';
            $resultStyle = 'color: var(--text-secondary); font-size: 11px;';
        }

        echo "<div class='trade-item' id='trade-{$row['raw_trade_id']}' data-result='{$dataResult}' data-wintype='{$winType}'>
                <div class='trade-item-header'>
                    <input type='checkbox' class='trade-select' value='{$row['raw_trade_id']}' onclick='event.stopPropagation(); updateSelectedCount();' checked>
                    <span class='trade-pair' onclick='loadTrade({$row['raw_trade_id']})'>{$row['pair_name']}</span>
                    <span class='trade-direction {$dirClass}' onclick='loadTrade({$row['raw_trade_id']})'>{$dirLabel}</span>
                </div>
                <div class='trade-time' onclick='loadTrade({$row['raw_trade_id']})'>ID: #{$row['raw_trade_id']} | {$istAlertTime} IST <span style='{$resultStyle}'>{$resultLabel}</span></div>
              </div>";
    }
} else {
    echo "<div style='color: var(--text-secondary); text-align: center; padding: 20px;'>No trades match these filters.</div>";
}

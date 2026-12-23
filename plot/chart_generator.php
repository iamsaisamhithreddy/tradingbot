<?php
require_once __DIR__ . '/chart_style.php';           // one chart style for PNG + PDF
/**
 * chart_generator.php
 * ---------------------------------------------------
 * Everything related to producing a single trade's candlestick
 * chart image: economic-news proximity lookup, CSV dataset routing,
 * and the GD-based chart renderer itself.
 *
 * Depends on globals from bootstrap.php: $conn, $istTimezone, $utcTimezone
 */

// ==========================================
// ECONOMIC NEWS PROXIMITY LOOKUP
// ==========================================
/**
 * Finds economic_events rows within $windowMinutes of a reference UTC epoch
 * timestamp (before, at, or after it). economic_events.event_time is stored
 * as an IST DATETIME (see manual_news.php), so the reference timestamp is
 * converted to IST before building the SQL range, and each matched row's
 * event_time is converted back to a UTC epoch for chart placement.
 */
function getNearbyEconomicEvents($conn, DateTimeZone $istTimezone, $referenceTimestampUTC, $windowMinutes = 15) {
    if (!$referenceTimestampUTC) return [];

    $windowSeconds = $windowMinutes * 60;
    $startIST = (new DateTime('@' . ($referenceTimestampUTC - $windowSeconds)))->setTimezone($istTimezone)->format('Y-m-d H:i:s');
    $endIST   = (new DateTime('@' . ($referenceTimestampUTC + $windowSeconds)))->setTimezone($istTimezone)->format('Y-m-d H:i:s');

    $query = "SELECT event_name, impact, event_time FROM economic_events
              WHERE event_time BETWEEN '" . $conn->real_escape_string($startIST) . "' AND '" . $conn->real_escape_string($endIST) . "'
              ORDER BY event_time ASC";
    $res = $conn->query($query);

    $events = [];
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $eventTimestamp = null;
            try {
                $eventTimestamp = (new DateTime($row['event_time'], $istTimezone))->getTimestamp();
            } catch (Exception $e) {}

            $events[] = [
                'event_name'     => $row['event_name'],
                'impact'         => (int)$row['impact'],
                'event_time_ist' => $row['event_time'],
                'timestamp'      => $eventTimestamp,
                'offset_minutes' => $eventTimestamp !== null ? round(($eventTimestamp - $referenceTimestampUTC) / 60) : null,
            ];
        }
    }
    return $events;
}

/**
 * Given a list of events from getNearbyEconomicEvents(), returns only the
 * single highest-impact one. Ties are broken by whichever is closest in
 * time to the reference timestamp (smallest absolute offset_minutes).
 */
function pickHighestImpactEvent(array $events) {
    if (empty($events)) return null;

    usort($events, function($a, $b) {
        if ($a['impact'] !== $b['impact']) {
            return $b['impact'] <=> $a['impact']; // higher impact first
        }
        return abs($a['offset_minutes'] ?? PHP_INT_MAX) <=> abs($b['offset_minutes'] ?? PHP_INT_MAX);
    });

    return $events[0];
}

// ==========================================
// GITHUB DAY-FILE FETCH (fallback when the local dataset folders do not have the day)
// One file = one pair on one IST trading day. Files are cached in plot/csv_cache/ so a day is downloaded once.
// plotFetchGithubDays() downloads many days at the same time (curl_multi) - this is what makes PDFs fast.
// ==========================================
function plotGithubSettings(): array
{
    static $s = null;
    if ($s !== null) return $s;
    $s = ['owner' => 'iamsaisamhithreddy', 'prefix' => 'Historical-Dataset-', 'branch' => 'main'];
    $cfg = __DIR__ . '/../upgrade_v2/config.php';                    // same repo settings as the backfill
    if (is_file($cfg)) {
        $txt = (string)@file_get_contents($cfg);
        foreach (['owner' => 'github_owner', 'prefix' => 'repo_prefix', 'branch' => 'branch'] as $k => $key) {
            if (preg_match("/'" . $key . "'\\s*=>\\s*'([^']+)'/", $txt, $m)) $s[$k] = $m[1];
        }
    }
    return $s;
}

function plotCacheDir(): string
{
    $d = __DIR__ . '/csv_cache';
    if (!is_dir($d)) @mkdir($d, 0755, true);
    return $d;
}

function plotCachedPath(string $pair, string $date): string
{
    if (!preg_match('/^[A-Z]{3,10}$/', $pair) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return '';
    $p = plotCacheDir() . "/FX_{$pair}-{$date}.csv";
    return (is_file($p) && filesize($p) > 100) ? $p : '';
}

function plotGithubUrl(string $pair, string $date): string
{
    $s = plotGithubSettings();
    return "https://raw.githubusercontent.com/{$s['owner']}/{$s['prefix']}" . substr($date, 0, 4) . "/{$s['branch']}/{$pair}/FX_{$pair}-{$date}.csv";
}

// one file, with a couple of retries (used only for the rare failures of the parallel download)
function plotGithubFetchOne(string $pair, string $date, string $path): ?string
{
    foreach ([0, 1, 3] as $pause) {
        if ($pause) sleep($pause);
        $tmp = $path . '.part' . getmypid();
        $fh = @fopen($tmp, 'wb'); if (!$fh) return null;
        $ch = curl_init(plotGithubUrl($pair, $date));
        curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 30, CURLOPT_ENCODING => '']);
        curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch); fclose($fh);
        if ($code === 200 && filesize($tmp) > 100) { @rename($tmp, $path); return $path; }
        @unlink($tmp);
        if ($code === 404) return null;                              // the day does not exist on GitHub
    }
    return null;
}

/**
 * Downloads many (PAIR, 'YYYY-MM-DD' IST date) day files at the same time.
 * Returns ['PAIR|DATE' => local path or null].
 */
function plotFetchGithubDays(array $items, int $parallel = 12): array
{
    $out = []; $todo = [];
    foreach ($items as [$pair, $date]) {
        $key = $pair . '|' . $date;
        if (isset($out[$key]) || isset($todo[$key])) continue;
        if (!preg_match('/^[A-Z]{3,10}$/', $pair) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { $out[$key] = null; continue; }
        $cached = plotCachedPath($pair, $date);
        if ($cached !== '') { $out[$key] = $cached; continue; }
        $todo[$key] = [$pair, $date, plotCacheDir() . "/FX_{$pair}-{$date}.csv", 0];
    }
    $keys = array_keys($todo);
    for ($i = 0; $i < count($keys); $i += $parallel) {
        $mh = curl_multi_init(); $hs = [];
        foreach (array_slice($keys, $i, $parallel) as $key) {
            [$pair, $date, $path] = $todo[$key];
            $tmp = $path . '.part' . getmypid();
            $fh = @fopen($tmp, 'wb'); if (!$fh) { $out[$key] = null; continue; }
            $ch = curl_init(plotGithubUrl($pair, $date));
            curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 30, CURLOPT_ENCODING => '']);
            curl_multi_add_handle($mh, $ch); $hs[$key] = [$ch, $fh, $tmp];
        }
        $running = 0;
        do { curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1.0); } while ($running > 0);
        foreach ($hs as $key => [$ch, $fh, $tmp]) {
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_multi_remove_handle($mh, $ch); curl_close($ch); fclose($fh);
            $path = $todo[$key][2];
            if ($code === 200 && filesize($tmp) > 100) { @rename($tmp, $path); $out[$key] = $path; }
            else { @unlink($tmp); $out[$key] = null; $todo[$key][3] = $code; }
        }
        curl_multi_close($mh);
    }
    foreach ($todo as $key => $t) {                                  // slow retry for failures that were not a clean 404
        if (($out[$key] ?? null) === null && $t[3] !== 404) $out[$key] = plotGithubFetchOne($t[0], $t[1], $t[2]);
    }
    if ($todo) plotPruneCache(3000);
    return $out;
}

function plotGithubDayCsv(string $pair, string $date): string
{
    $r = plotFetchGithubDays([[$pair, $date]]);
    return $r[$pair . '|' . $date] ?? '';
}

// keep the cache from growing forever: drop the oldest files beyond $maxFiles
function plotPruneCache(int $maxFiles): void
{
    $files = glob(plotCacheDir() . '/FX_*.csv') ?: [];
    if (count($files) <= $maxFiles) return;
    usort($files, function ($a, $b) { return filemtime($a) <=> filemtime($b); });
    foreach (array_slice($files, 0, count($files) - $maxFiles) as $f) @unlink($f);
}

// download (in parallel) every day file the given trades need and that is not already on disk. $rows need pair_name + signal_generation_ist
function plotPrefetchForTrades(array $rows): array
{
    $items = [];
    foreach ($rows as $r) {
        $pair = strtoupper(str_replace(['/', '_', ' '], '', trim((string)($r['pair_name'] ?? ''))));
        $at = (string)($r['signal_generation_ist'] ?? '');
        if ($pair === '' || strlen($at) < 10) continue;
        if (getCsvPath($pair, $at, false) !== '') continue;           // already available locally or in the cache
        $items[] = [$pair, substr($at, 0, 10)];
    }
    if (!$items) return ['days' => 0, 'fetched' => 0];
    $got = plotFetchGithubDays($items);
    $ok = 0; foreach ($got as $p) if ($p) $ok++;
    return ['days' => count($got), 'fetched' => $ok];
}

// ==========================================
// ROUTING LOGIC FOR ALL DATASET DIRECTORIES
// ==========================================

function getCsvPath(string $pairName, string $alertTimeStr, bool $allowRemote = true): string
{
    global $istTimezone, $utcTimezone;

    $cleanPair = strtoupper(str_replace(['/', '_', ' '], '', trim($pairName)));
    $fileName  = "FX_" . $cleanPair . ".csv";

    /*
     * IMPORTANT:
     * Database signal_generation_ist is stored as an IST datetime (for every row).
     * Convert explicitly as IST before getting the Unix timestamp.
     */
    $timestamp = 0;

    try {
        $dt = new DateTime($alertTimeStr, $istTimezone);
        $timestamp = $dt->getTimestamp();
    } catch (Exception $e) {
        $timestamp = strtotime($alertTimeStr);
    }

    if (!$timestamp) {
        error_log("CSV ROUTING ERROR: Invalid alert time: " . $alertTimeStr);
        return '';
    }

    /*
     * Locate the main dataset directory.
     */
    $possibleBaseDirs = [
        __DIR__ . '/dataset',
        __DIR__ . '/../dataset',
        __DIR__ . '/../../dataset',
        (!empty($_SERVER['DOCUMENT_ROOT']) ? rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/dataset' : ''),
    ];

    $datasetDir = '';

    foreach ($possibleBaseDirs as $candidate) {
        if (is_dir($candidate)) {
            $datasetDir = rtrim($candidate, '/');
            break;
        }
    }

    /*
     * Additional parent-directory search.
     */
    if (!$datasetDir) {
        $dir = __DIR__;

        for ($i = 0; $i < 5; $i++) {
            $dir = dirname($dir);

            if (is_dir($dir . '/dataset')) {
                $datasetDir = $dir . '/dataset';
                break;
            }
        }
    }

    if (!$datasetDir) {
        // no local dataset folder at all: use the GitHub day file (cached)
        $istDayOnly = (new DateTime('@' . $timestamp))->setTimezone($istTimezone)->format('Y-m-d');
        $c = plotCachedPath($cleanPair, $istDayOnly);
        if ($c === '' && $allowRemote) $c = plotGithubDayCsv($cleanPair, $istDayOnly);
        return $c;
    }

    /*
     * Exact historical routing:
     *
     * < 2025-06-01       BEFORE-JUN-2025
     * < 2026-03-01       JUN-2025 TO FEB-2026
     * >= 2026-03-01      dataset
     */
    $cutoffBeforeJune = strtotime('2025-06-01 00:00:00 UTC');
    $cutoffMarch2026   = strtotime('2026-03-01 00:00:00 UTC');

    $candidatePaths = [];

    if ($timestamp < $cutoffBeforeJune) {

        // Date-specific historical file: BEFORE-JUN-2025/PAIR/FX_PAIR-YYYY-MM-DD.csv
        // signal_generation_ist for these trades was stored as IST, so date string is already IST date
        $alertDate    = substr($alertTimeStr, 0, 10); // 'YYYY-MM-DD' (IST date)
        $dateFileName = 'FX_' . $cleanPair . '-' . $alertDate . '.csv';
        $candidatePaths[] = $datasetDir . '/BEFORE-JUN-2025/' . $cleanPair . '/' . $dateFileName;
        // (the rolling file is only a LAST-resort fallback below, after the exact day has been tried on GitHub)

    } elseif ($timestamp < $cutoffMarch2026) {

        // June 2025 through February 2026
        $candidatePaths[] =
            $datasetDir . '/JUN-2025 TO FEB-2026/' . $fileName;

    } else {

        // March 2026 onward — dated file inside per-pair subfolder
        // e.g. dataset/dataset/AUDCAD/FX_AUDCAD-2026-09-15.csv
        $alertDate = (new DateTime('@' . $timestamp))
                        ->setTimezone($istTimezone)
                        ->format('Y-m-d');

        $candidatePaths[] = $datasetDir . '/dataset/' . $cleanPair
                          . '/FX_' . $cleanPair . '-' . $alertDate . '.csv';

    }

    /*
     * 1) exact files for this day first
     * 2) the GitHub day file for this IST day (downloaded once, then cached in plot/csv_cache)
     * 3) only then the loose / rolling fallbacks (they may belong to a different period)
     */
    foreach (array_values(array_unique($candidatePaths)) as $exact) {
        if (file_exists($exact) && is_readable($exact)) return $exact;
    }
    $istDay = (new DateTime('@' . $timestamp))->setTimezone($istTimezone)->format('Y-m-d');
    $cachedDay = plotCachedPath($cleanPair, $istDay);
    if ($cachedDay !== '') return $cachedDay;
    if ($allowRemote) {
        $remoteDay = plotGithubDayCsv($cleanPair, $istDay);
        if ($remoteDay !== '') return $remoteDay;
    }

    /*
     * Fallback paths in case a file was placed in a different folder.
     */
    // Fallback: date-specific historical (catches any routing miss above)
    $alertDate = substr($alertTimeStr, 0, 10);
    $candidatePaths[] = $datasetDir . '/BEFORE-JUN-2025/' . $cleanPair . '/FX_' . $cleanPair . '-' . $alertDate . '.csv';
    $candidatePaths[] = $datasetDir . '/BEFORE-JUN-2025/' . $fileName;
    $candidatePaths[] = $datasetDir . '/JUN-2025 TO FEB-2026/' . $fileName;
    $candidatePaths[] = $datasetDir . '/dataset/' . $fileName;
    $candidatePaths[] = $datasetDir . '/' . $fileName;

    /*
     * Remove duplicate paths while preserving order.
     */
    $candidatePaths = array_values(array_unique($candidatePaths));

    foreach ($candidatePaths as $path) {
        if (file_exists($path) && is_readable($path)) {
            error_log(
                "CSV ROUTING SUCCESS: pair={$cleanPair} " .
                "timestamp={$timestamp} " .
                "date=" . gmdate('Y-m-d H:i:s', $timestamp) .
                " path={$path}"
            );

            return $path;
        }
    }

    if ($allowRemote) error_log(
        "CSV NOT FOUND: pair={$cleanPair}, " .
        "alertTime={$alertTimeStr}, " .
        "timestamp={$timestamp}, " .
        "searched=" . implode(' | ', $candidatePaths)
    );

    return '';
}
// ==========================================
// CSV TIMESTAMP PARSER
 // ==========================================

function parseCsvTimestamp($value): int
{
    $value = trim((string)$value);

    if ($value === '') {
        return 0;
    }

    // Unix timestamp in milliseconds.
    if (ctype_digit($value) && strlen($value) >= 13) {
        return (int) floor(((int)$value) / 1000);
    }

    // Unix timestamp in seconds.
    if (ctype_digit($value) && strlen($value) >= 9) {
        return (int) $value;
    }

    // Normalize common ISO-8601 UTC suffix.
    $normalized = str_replace('T', ' ', $value);
    $normalized = preg_replace('/\\.\\d+Z$/', '', $normalized);
    $normalized = preg_replace('/Z$/', '', $normalized);
    $normalized = trim($normalized);

    try {
        // CSV timestamps are treated as UTC unless an explicit offset exists.
        $dt = new DateTime($normalized, new DateTimeZone('UTC'));
        return $dt->getTimestamp();
    } catch (Exception $e) {
        $fallback = strtotime($value . ' UTC');
        return $fallback !== false ? (int)$fallback : 0;
    }
}

// ==========================================
// GD CHART RENDERER ENGINE
// ==========================================
function resolveOutcomeTimestamp($value, int $alertTimestamp = 0): ?int
{
    global $istTimezone, $utcTimezone;
    $value = trim((string)$value);
    if ($value === '' || $value === '0000-00-00 00:00:00') return null;

    // signal_evaluation is stored in IST for every row
    try { return (new DateTime($value, $istTimezone))->getTimestamp(); } catch (Exception $e) { return null; }
}

function generateTradeChartGD($tradeId, $savePath = null) {
    global $conn, $istTimezone, $utcTimezone;

    // 1. Fetch trade info
    $query = "SELECT p.*, o.trade_result, o.signal_evaluation, o.win_loss_price, o.win_type,
                     (TIMESTAMPDIFF(SECOND,'1970-01-01 00:00:00',p.signal_generation_ist)-19800) AS trigger_unixtime
              FROM prediction_trade_data p
              LEFT JOIN trade_outcome_details o ON p.raw_trade_id = o.raw_trade_id
              WHERE p.raw_trade_id = " . (int)$tradeId . " LIMIT 1";
    $res = $conn->query($query);
    $tradeRes = $res ? $res->fetch_assoc() : null;
    if (!$tradeRes) return false;

    $alertTimeUTC = $tradeRes['signal_generation_ist'] ?? '';
    if (empty($alertTimeUTC) || $alertTimeUTC === '0000-00-00 00:00:00') {
        return false;
    }

    /*
     * signal_generation_ist is stored as IST for every row (no historical/live split any more),
     * so it is always parsed as Asia/Kolkata. (variable name $alertTimeUTC kept; value is IST)
     */
    try {
        $alertDT = new DateTime($alertTimeUTC, $istTimezone);
        $alertTimestamp = $alertDT->getTimestamp();
    } catch (Exception $e) {
        $alertTimestamp = strtotime($alertTimeUTC . ' Asia/Kolkata');
    }

    if (!$alertTimestamp) {
        error_log("CHART TIME ERROR: Invalid alert time: " . $alertTimeUTC);
        return false;
    }

    $csvPath = getCsvPath($tradeRes['pair_name'], $alertTimeUTC);

    error_log("========== TRADE CHART DEBUG ==========");
    error_log("Trade ID: " . (int)$tradeId);
    error_log("Pair: " . ($tradeRes['pair_name'] ?? ''));
    error_log("Alert UTC: " . $alertTimeUTC);
    error_log("Alert Unix: " . $alertTimestamp);
    error_log("Alert UTC Converted: " . gmdate('Y-m-d H:i:s', $alertTimestamp));
    error_log("CSV Path: " . ($csvPath ?: '[EMPTY]'));
    error_log("CSV Exists: " . (($csvPath && file_exists($csvPath)) ? 'YES' : 'NO'));
    error_log("CSV Readable: " . (($csvPath && is_readable($csvPath)) ? 'YES' : 'NO'));
    error_log("=======================================");

    if (empty($csvPath) || !file_exists($csvPath) || !is_readable($csvPath)) {
        return false;
    }

    $candlestickData = [];
    $volumeData = [];
    $patternAlerts = [];

    $windowStart = $alertTimestamp - 14400; // 4 hours before
    $windowEnd   = $alertTimestamp + 28800; // 8 hours after

    $last_day = null;
    $is_header = true;
    $totalCsvRows = 0;
    $validTimestampRows = 0;
    $skippedBeforeWindow = 0;
    $skippedAfterWindow = 0;

    if (($handle = fopen($csvPath, "r")) !== FALSE) {
        while (($row = fgetcsv($handle, 1000, ",")) !== FALSE) {
            $totalCsvRows++;

            if ($is_header) {
                $is_header = false;
                continue;
            }
            if (count($row) < 6) continue; // historical CSVs have 6 cols (no volume)

            $time = parseCsvTimestamp($row[0]);

            if ($time <= 0) {
                continue;
            }

            $validTimestampRows++;

            if ($time < $windowStart) {
                $skippedBeforeWindow++;
                continue;
            }

            if ($time > $windowEnd) {
                $skippedAfterWindow++;
                /*
                 * Only break when the CSV is chronologically sorted.
                 * Historical files are expected to be sorted, but do not
                 * assume this for malformed/unsorted files.
                 */
                continue;
            }

            $open  = (float)$row[1];
            $high  = (float)$row[2];
            $low   = (float)$row[3];
            $close = (float)$row[4];
            $pattern_alert = isset($row[5]) ? trim($row[5]) : '0';
            $volume = isset($row[6]) ? (float)$row[6] : 0.0; // not present in historical CSVs

            $current_day = date('Y-m-d', $time);
            if ($last_day === null) {
                $last_day = $current_day;
            }
            if ($current_day != $last_day) {
                $patternAlerts[] = [
                    'time' => $time,
                    'type' => 'new_day'
                ];
                $last_day = $current_day;
            }

            $candlestickData[] = [
                'time' => $time,
                'open' => $open,
                'high' => $high,
                'low' => $low,
                'close' => $close
            ];

            $volumeData[] = [
                'time' => $time,
                'value' => $volume,
                'is_green' => ($close > $open)
            ];

            if (!empty($pattern_alert) && $pattern_alert !== '0') {
                $patternAlerts[] = [
                    'time' => $time,
                    'type' => 'custom',
                    'text' => $pattern_alert
                ];
            }
        }
        fclose($handle);
    }

    error_log(
        "CSV READ SUMMARY: trade=" . (int)$tradeId .
        " totalRows=" . $totalCsvRows .
        " validTimestampRows=" . $validTimestampRows .
        " beforeWindow=" . $skippedBeforeWindow .
        " afterWindow=" . $skippedAfterWindow .
        " candlesInWindow=" . count($candlestickData) .
        " windowStartUTC=" . gmdate('Y-m-d H:i:s', $windowStart) .
        " windowEndUTC=" . gmdate('Y-m-d H:i:s', $windowEnd)
    );

    // Alert entry marker
    $patternAlerts[] = [
        'time' => $alertTimestamp,
        'type' => 'alert_entry',
        'text' => 'ALERT ENTRY'
    ];

    // Win/Loss Outcome marker
    $wtLabel = (($tradeRes['win_type'] ?? '') !== '' && strtolower((string)($tradeRes['trade_result'] ?? '')) === 'win') ? ' (' . $tradeRes['win_type'] . ')' : '';
    $winLossTimestamp = resolveOutcomeTimestamp(
        $tradeRes['signal_evaluation'] ?? '',
        $alertTimestamp
    );

    if ($winLossTimestamp !== null) {
        $outcomeVal = strtolower($tradeRes['trade_result'] ?? '');
        // mark the trade candle(s): Direct = candle 1 only; MTG1 win / loss = candle 1 then candle 2
        if ($outcomeVal === 'win' || $outcomeVal === 'loss') {
            if ($outcomeVal === 'win' && strtolower((string)($tradeRes['win_type'] ?? '')) === 'direct') {
                $patternAlerts[] = ['time' => $winLossTimestamp, 'type' => 'trade_candle', 'text' => 'TRADE 1'];
            } else {
                $patternAlerts[] = ['time' => $winLossTimestamp - 300, 'type' => 'trade_candle', 'text' => 'TRADE 1'];
                $patternAlerts[] = ['time' => $winLossTimestamp, 'type' => 'trade_candle', 'text' => 'TRADE 2 (MTG1)'];
            }
        }
        if ($outcomeVal === 'win') {
            $patternAlerts[] = [
                'time' => $winLossTimestamp,
                'type' => 'win_outcome',
                'text' => 'WIN OUTCOME'
            ];
        } elseif ($outcomeVal === 'loss') {
            $patternAlerts[] = [
                'time' => $winLossTimestamp,
                'type' => 'loss_outcome',
                'text' => 'LOSS OUTCOME'
            ];
        }
    }

    // Economic news within +/-15 minutes of the win/loss resolution (highest impact only)
    if ($winLossTimestamp !== null) {
        $nearbyNewsEvents = getNearbyEconomicEvents($conn, $istTimezone, $winLossTimestamp, 15);
        $topNewsEvent = pickHighestImpactEvent($nearbyNewsEvents);
        if ($topNewsEvent !== null && $topNewsEvent['timestamp'] !== null) {
            $patternAlerts[] = [
                'time' => $topNewsEvent['timestamp'],
                'type' => 'news_event',
                'text' => $topNewsEvent['event_name'],
                'impact' => $topNewsEvent['impact']
            ];
        }
    }

    // Sort alerts by time
    usort($patternAlerts, function($a, $b) {
        return $a['time'] <=> $b['time'];
    });

    // Unified chart style (plot/chart_style.php): C1-C5, S1..Sn streak, #n candle numbers, WIN/lose per candle,
    // target + C3 50% lines, TRADE / MTG1 bands. Falls back to the old renderer below only if it cannot draw.
    if (function_exists('plotRenderStrategyChart')) {
        $styled = plotRenderStrategyChart($candlestickData, $tradeRes, (int)$alertTimestamp, $winLossTimestamp, $savePath);
        if ($styled === true) return true;
    }

    // 2. Initialize Image (Aspect ratio 1.8 matching FPDF)
    $imgWidth = 1200;
    $imgHeight = 670;

    $im = imagecreatetruecolor($imgWidth, $imgHeight);

    // Allocate Colors
    $bgColor = imagecolorallocate($im, 11, 15, 25);         // #0b0f19 primary bg
    $panelColor = imagecolorallocate($im, 11, 18, 31);      // #0b121f chart area bg
    $cardBgColor = imagecolorallocate($im, 19, 27, 46);     // #131b2e card bg
    $cardBorderColor = imagecolorallocate($im, 51, 65, 85); // #334155 card border
    $gridColor = imagecolorallocate($im, 30, 41, 59);       // #1e293b grid lines
    $textColor = imagecolorallocate($im, 148, 163, 184);   // #94a3b8 text-secondary
    $whiteColor = imagecolorallocate($im, 248, 250, 252);   // #f8fafc white
    $greenColor = imagecolorallocate($im, 16, 185, 129);    // #10b981 emerald
    $redColor = imagecolorallocate($im, 239, 68, 68);       // #ef4444 soft red
    $yellowColor = imagecolorallocate($im, 251, 191, 36);   // #fbbf24 amber
    $blueColor = imagecolorallocate($im, 59, 130, 246);     // #3b82f6 blue
    $newsImpact2Color = imagecolorallocate($im, 249, 115, 22); // #f97316 orange (impact 2)
    $newsImpact1Color = imagecolorallocate($im, 168, 85, 247);  // #a855f7 violet (impact 1)

    // 4. Draw Chart Area
    $chartX1 = 15;
    $chartY1 = 15;
    $chartX2 = 1185;
    $chartY2 = 655;

    imagefilledrectangle($im, $chartX1, $chartY1, $chartX2, $chartY2, $panelColor);
    imagerectangle($im, $chartX1, $chartY1, $chartX2, $chartY2, $cardBorderColor);

    $plotX1 = $chartX1 + 10;
    $plotY1 = $chartY1 + 15;
    $plotX2 = $chartX2 - 70;
    $plotY2 = $chartY2 - 30;

    $plotWidth = $plotX2 - $plotX1;
    $plotHeight = $plotY2 - $plotY1;

    if (empty($candlestickData)) {
        imagestring($im, 4, $chartX1 + 100, $chartY1 + 100, "No candlestick data available", $textColor);
        if ($savePath) {
            imagepng($im, $savePath);
        } else {
            imagepng($im);
        }
        imagedestroy($im);
        return true;
    }

    $prices = [];
    foreach ($candlestickData as $c) {
        $prices[] = $c['high'];
        $prices[] = $c['low'];
    }
    $prices[] = (float)$tradeRes['price_target'];
    if ($tradeRes['win_loss_price'] !== null) {
        $prices[] = (float)$tradeRes['win_loss_price'];
    }

    $maxPrice = max($prices);
    $minPrice = min($prices);
    $priceRange = $maxPrice - $minPrice;
    if ($priceRange == 0) $priceRange = 0.0001;

    // Add 10% padding
    $maxPrice += $priceRange * 0.10;
    $minPrice -= $priceRange * 0.10;
    $priceRange = $maxPrice - $minPrice;

    $priceToY = function($price) use ($plotY1, $plotY2, $plotHeight, $minPrice, $maxPrice, $priceRange) {
        return $plotY2 - (($price - $minPrice) / $priceRange) * $plotHeight;
    };

    // Draw horizontal grid lines and price labels
    $gridCount = 5;
    for ($i = 0; $i <= $gridCount; $i++) {
        $gridPrice = $minPrice + ($priceRange / $gridCount) * $i;
        $gridY = $priceToY($gridPrice);
        imageline($im, $plotX1, $gridY, $plotX2, $gridY, $gridColor);

        $priceLabel = number_format($gridPrice, 5);
        imagestring($im, 2, $plotX2 + 5, $gridY - 6, $priceLabel, $textColor);
    }

    // X-axis coordinate mapping:
    $numCandles = count($candlestickData);
    $candleWidth = $plotWidth / $numCandles;

    // Draw vertical hourly gridlines and label time at bottom
    $labelInterval = max(1, floor($numCandles / 8));
    for ($i = 0; $i < $numCandles; $i++) {
        $c = $candlestickData[$i];
        $cX = $plotX1 + $i * $candleWidth + $candleWidth / 2;

        $dt = new DateTime("@" . $c['time']);
        $dt->setTimezone($istTimezone);
        $minute = $dt->format('i');
        if ($minute === '00' || $i % $labelInterval == 0) {
            imageline($im, $cX, $plotY1, $cX, $plotY2, $gridColor);
            $timeStr = $dt->format('H:i');
            imagestring($im, 2, $cX - 15, $plotY2 + 5, $timeStr, $textColor);
        }
    }

    // alertStartX is computed after candles are drawn (see below)

    // Draw candlesticks & Volume
    $maxVol = 0;
    foreach ($volumeData as $v) {
        if ($v['value'] > $maxVol) $maxVol = $v['value'];
    }
    if ($maxVol == 0) $maxVol = 1;

    for ($i = 0; $i < $numCandles; $i++) {
        $c = $candlestickData[$i];
        $v = $volumeData[$i];

        $cX = $plotX1 + $i * $candleWidth + $candleWidth / 2;
        $w = max(1, floor($candleWidth * 0.7));

        $cOpenY = $priceToY($c['open']);
        $cCloseY = $priceToY($c['close']);
        $cHighY = $priceToY($c['high']);
        $cLowY = $priceToY($c['low']);

        $cColor = $v['is_green'] ? $greenColor : $redColor;
        imageline($im, $cX, $cHighY, $cX, $cLowY, $cColor);

        $topY = min($cOpenY, $cCloseY);
        $bottomY = max($cOpenY, $cCloseY);
        if ($bottomY - $topY < 1) {
            $bottomY = $topY + 1;
        }
        imagefilledrectangle($im, $cX - $w/2, $topY, $cX + $w/2, $bottomY, $cColor);

        // Draw Volume bar
        $volHeight = ($v['value'] / $maxVol) * 50;
        $volY1 = $plotY2 - $volHeight;
        $volY2 = $plotY2;
        imagefilledrectangle($im, $cX - $w/2, $volY1, $cX + $w/2, $volY2, $cColor);
    }

    // Draw target price line on top of candlesticks
    $alertStartX = $plotX1;
    for ($i = 0; $i < $numCandles; $i++) {
        if ($alertTimestamp >= $candlestickData[$i]['time'] && $alertTimestamp < ($candlestickData[$i]['time'] + 300)) {
            $startIndex = max(0, $i - 3);
            $alertStartX = $plotX1 + $startIndex * $candleWidth + $candleWidth / 2;
            break;
        }
    }

    $targetPriceY = $priceToY((float)$tradeRes['price_target']);
    $targetColor  = imagecolorallocate($im, 251, 191, 36); // amber — distinct from loss red
    for ($x = $alertStartX; $x < $plotX2; $x += 10) {
        imageline($im, $x, $targetPriceY, min($x + 5, $plotX2), $targetPriceY, $targetColor);
    }
    imagestring($im, 2, $plotX2 - 185, $targetPriceY - 14, "TARGET: " . number_format($tradeRes['price_target'], 5), $targetColor);

    // Draw Markers
    foreach ($patternAlerts as $a) {
        $cIndex = -1;
        for ($i = 0; $i < $numCandles; $i++) {
            if ($a['time'] >= $candlestickData[$i]['time'] && $a['time'] < ($candlestickData[$i]['time'] + 300)) {
                $cIndex = $i;
                break;
            }
        }
        if ($cIndex === -1) continue;

        $c = $candlestickData[$cIndex];
        $cX = $plotX1 + $cIndex * $candleWidth + $candleWidth / 2;

        if ($a['type'] === 'alert_entry') {
            $cLowY = $priceToY($c['low']);
            $arrowY1 = $cLowY + 25;
            $arrowY2 = $cLowY + 10;

            imageline($im, $cX, $arrowY1, $cX, $arrowY2, $yellowColor);
            imageline($im, $cX-1, $arrowY1, $cX-1, $arrowY2, $yellowColor);
            imagefilledpolygon($im, [
                $cX, $arrowY2 - 3,
                $cX - 6, $arrowY2 + 3,
                $cX + 6, $arrowY2 + 3
            ], 3, $yellowColor);

            imagestring($im, 2, $cX - 35, $arrowY1 + 4, "ALERT ENTRY", $yellowColor);
        }
        elseif ($a['type'] === 'win_outcome') {
            $cHighY = $priceToY($c['high']);
            $arrowY1 = $cHighY - 25;
            $arrowY2 = $cHighY - 10;

            imageline($im, $cX, $arrowY1, $cX, $arrowY2, $greenColor);
            imageline($im, $cX-1, $arrowY1, $cX-1, $arrowY2, $greenColor);
            imagefilledpolygon($im, [
                $cX, $arrowY2 + 3,
                $cX - 6, $arrowY2 - 3,
                $cX + 6, $arrowY2 - 3
            ], 3, $greenColor);

            imagestring($im, 2, $cX - 35, $arrowY1 - 15, "WIN OUTCOME" . $wtLabel, $greenColor);
        }
        elseif ($a['type'] === 'loss_outcome') {
            $cHighY = $priceToY($c['high']);
            $arrowY1 = $cHighY - 25;
            $arrowY2 = $cHighY - 10;

            imageline($im, $cX, $arrowY1, $cX, $arrowY2, $redColor);
            imageline($im, $cX-1, $arrowY1, $cX-1, $arrowY2, $redColor);
            imagefilledpolygon($im, [
                $cX, $arrowY2 + 3,
                $cX - 6, $arrowY2 - 3,
                $cX + 6, $arrowY2 - 3
            ], 3, $redColor);

            imagestring($im, 2, $cX - 40, $arrowY1 - 15, "LOSS OUTCOME", $redColor);
        }
        elseif ($a['type'] === 'trade_candle') {
            $cLowY2 = $priceToY($c['low']);
            imagestring($im, 2, $cX - 12, $cLowY2 + 6, $a['text'], $blueColor);
        }
        elseif ($a['type'] === 'custom') {
            $cHighY = $priceToY($c['high']);
            $arrowY1 = $cHighY - 20;
            $arrowY2 = $cHighY - 5;

            imageline($im, $cX, $arrowY1, $cX, $arrowY2, $blueColor);
            imagefilledpolygon($im, [
                $cX, $arrowY2 + 2,
                $cX - 4, $arrowY2 - 2,
                $cX + 4, $arrowY2 - 2
            ], 3, $blueColor);

            imagestring($im, 2, $cX - 5, $arrowY1 - 12, $a['text'], $blueColor);
        }
        elseif ($a['type'] === 'new_day') {
            for ($y = $plotY1; $y < $plotY2; $y += 10) {
                imageline($im, $cX, $y, $cX, min($y + 5, $plotY2), $blueColor);
            }
            imagestring($im, 1, $cX - 15, $plotY1 + 10, "New Day", $blueColor);
        }
        elseif ($a['type'] === 'news_event') {
            $cHighY = $priceToY($c['high']);
            $arrowY1 = $cHighY - 40;
            $arrowY2 = $cHighY - 25;

            $impactVal = isset($a['impact']) ? (int)$a['impact'] : 1;
            if ($impactVal >= 3) {
                $newsColor = $redColor; // highest impact tier
            } elseif ($impactVal === 2) {
                $newsColor = $newsImpact2Color;
            } else {
                $newsColor = $newsImpact1Color;
            }

            imageline($im, $cX, $arrowY1, $cX, $arrowY2, $newsColor);
            imagefilledpolygon($im, [
                $cX, $arrowY2 + 2,
                $cX - 4, $arrowY2 - 2,
                $cX + 4, $arrowY2 - 2
            ], 3, $newsColor);

            // GD's built-in bitmap fonts only support Latin-1, so keep labels ASCII
            $newsLabel = 'NEWS[' . $impactVal . ']: ' . substr($a['text'], 0, 18);
            imagestring($im, 1, $cX - 25, $arrowY1 - 12, $newsLabel, $newsColor);
        }
    }

    // Save or output
    if ($savePath) {
        imagepng($im, $savePath);
    } else {
        header('Content-Type: image/png');
        imagepng($im);
    }

    imagedestroy($im);
    return true;
}
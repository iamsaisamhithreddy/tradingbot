<?php
/**
 * history.php: 5-minute candle files for any day, 2016 → today
 *
 * RULE (Nov 2026):
 *   • CURRENT WEEK (Monday → today, IST)  → ONLY your hosting's live folder  dataset/dataset/{PAIR}/FX_{PAIR}-{day}.csv
 *   • EVERY OTHER DAY                     → ONLY GitHub:
 *         1. Historical-Dataset-{YEAR}/{PAIR}/FX_{PAIR}-{day}.csv
 *         2. tradingbot/dataset/dataset/{PAIR}/FX_{PAIR}-{day}.csv   (recent days not yet in the yearly repo)
 *   • Nothing downloaded is kept on the hosting: files go to a temporary folder for THIS request only and
 *     the whole folder is deleted when the request ends. The old permanent cache (notify_data/hist) is
 *     removed automatically, a few hundred files per request.
 *
 * Functions used by atr.php, candles.php, sim_day.php, news_impact.php:
 *   hist_day($pair, $day)        candles of one IST day keyed by unix time: ['o','h','l','c']
 *   hist_prefetch([[pair, day]]) download many days in parallel before a loop
 *   hist_live_dir()              the hosting's live candle folder
 */

const HIST_URL      = 'https://raw.githubusercontent.com/iamsaisamhithreddy/Historical-Dataset-%d/main/%s/FX_%s-%s.csv';
const HIST_URL2     = 'https://raw.githubusercontent.com/iamsaisamhithreddy/tradingbot/main/dataset/dataset/%s/FX_%s-%s.csv';
const HIST_FIRST    = 2016;         // first Historical-Dataset-YEAR repo
const HIST_PARALLEL = 48;           // requests in flight at once (multiplexed over a few HTTP/2 connections)

function hist_live_dir(): ?string {
    static $d = false;
    if ($d !== false) return $d;
    foreach (array_filter([($_SERVER['DOCUMENT_ROOT'] ?? '') ? $_SERVER['DOCUMENT_ROOT'] . '/dataset/dataset' : '',
                           __DIR__ . '/../dataset/dataset', dirname(__DIR__, 2) . '/public_html/dataset/dataset']) as $x) {
        if (is_dir($x)) return $d = rtrim($x, '/');
    }
    return $d = null;
}

function hist_today(): string { return (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d'); }
/** Monday of the current IST week (Y-m-d). Days from here to today come from the hosting. */
function hist_week_start(): string {
    $now = new DateTime('now', new DateTimeZone('Asia/Kolkata'));
    return $now->modify('-' . ((int)$now->format('N') - 1) . ' days')->format('Y-m-d');
}
function hist_is_current_week(string $day): bool { return $day >= hist_week_start() && $day <= hist_today(); }

/** per-request temp folder; deleted (with everything in it) when the request ends */
function hist_tmp_dir(): string {
    static $dir = null;
    if ($dir !== null) return $dir;
    $base = defined('DATA_DIR') ? DATA_DIR : sys_get_temp_dir();
    $dir = rtrim($base, '/\\') . '/hist_tmp_' . getmypid() . '_' . bin2hex(random_bytes(4));
    @mkdir($dir, 0700, true);
    register_shutdown_function(function () use ($dir) {
        foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($dir);
    });
    hist_purge_old();                                        // also clean up after older versions / killed requests
    return $dir;
}

/** delete the old permanent cache (notify_data/hist) and stale temp folders, a bounded amount per request */
function hist_purge_old(int $budget = 400): void {
    if (!defined('DATA_DIR')) return;
    $n = 0;
    foreach (glob(DATA_DIR . '/hist_tmp_*', GLOB_ONLYDIR) ?: [] as $d) {          // temp folders left by killed requests
        if (filemtime($d) > time() - 3600) continue;
        foreach (glob($d . '/*') ?: [] as $f) { @unlink($f); $n++; }
        @rmdir($d);
    }
    $old = DATA_DIR . '/hist';
    if (!is_dir($old)) return;
    foreach (glob($old . '/*', GLOB_ONLYDIR) ?: [] as $pd) {
        foreach (glob($pd . '/*') ?: [] as $f) { @unlink($f); if (++$n >= $budget) return; }
        @rmdir($pd);
    }
    @rmdir($old);
}

/** in-request state: path (file to read), '' (no data that day) or null (not fetched yet) */
function hist_state(string $pair, string $day, ?string $set = null): ?string {
    static $s = [];
    if ($set !== null) $s["$pair|$day"] = $set;
    return $s["$pair|$day"] ?? null;
}

/** local path for the day if known, '' if no data, null if it still has to be downloaded */
function hist_local(string $pair, string $day): ?string {
    if (hist_is_current_week($day)) {                                   // current week: hosting only
        $live = hist_live_dir();
        $p = $live ? "$live/$pair/FX_$pair-$day.csv" : '';
        return ($p && is_file($p)) ? $p : '';
    }
    if ((int)substr($day, 0, 4) < HIST_FIRST || $day > hist_today()) return '';
    return hist_state($pair, $day);
}

/** download many [pair, day] files from GitHub in parallel into this request's temp folder */
function hist_prefetch(array $wanted): void {
    $todo = [];
    foreach ($wanted as [$pair, $day]) if (hist_local($pair, $day) === null) $todo["$pair|$day"] = [$pair, $day];
    if (!$todo) return;
    if (!function_exists('curl_multi_init')) {                          // no curl_multi: one by one
        foreach ($todo as [$pair, $day]) hist_fetch_one($pair, $day);
        return;
    }
    $tmp = hist_tmp_dir();
    // ONE multi handle for the whole fetch: its connection cache keeps the TLS connection to GitHub open, and
    // HTTP/2 multiplexing sends many requests over it (far faster than a new connection per file)
    $mh = curl_multi_init();
    if (defined('CURLMOPT_PIPELINING') && defined('CURLPIPE_MULTIPLEX')) curl_multi_setopt($mh, CURLMOPT_PIPELINING, CURLPIPE_MULTIPLEX);
    if (defined('CURLMOPT_MAX_HOST_CONNECTIONS')) curl_multi_setopt($mh, CURLMOPT_MAX_HOST_CONNECTIONS, 6);
    foreach ([0, 1] as $pass) {                                         // 0: yearly repo, 1: tradingbot repo
        $retry = [];
        foreach (array_chunk(array_values($todo), HIST_PARALLEL) as $chunk) {
            $hs = [];
            foreach ($chunk as [$pair, $day]) {
                $url = $pass === 0 ? sprintf(HIST_URL, (int)substr($day, 0, 4), $pair, $pair, $day) : sprintf(HIST_URL2, $pair, $pair, $day);
                $ch = curl_init($url);
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 25,
                                        CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => 'TradeedifyApp/1.0', CURLOPT_ENCODING => '',
                                        CURLOPT_HTTP_VERSION => defined('CURL_HTTP_VERSION_2TLS') ? CURL_HTTP_VERSION_2TLS : CURL_HTTP_VERSION_1_1]);
                curl_multi_add_handle($mh, $ch); $hs[] = [$ch, $pair, $day];
            }
            do { $st = curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 1.0); } while ($run && $st === CURLM_OK);
            foreach ($hs as [$ch, $pair, $day]) {
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $body = (string)curl_multi_getcontent($ch);
                curl_multi_remove_handle($mh, $ch); curl_close($ch);
                if ($code === 200 && strpos($body, 'time,') === 0) {
                    $path = "$tmp/FX_$pair-$day.csv";
                    hist_state($pair, $day, @file_put_contents($path, $body) !== false ? $path : '');
                } elseif ($code === 404 && $pass === 1) {
                    hist_state($pair, $day, '');                        // in neither repo: weekend / holiday
                } else {
                    $retry["$pair|$day"] = [$pair, $day];               // 404 in yearly repo -> tradingbot; errors -> retried below
                }
            }
        }
        if (!$retry) break;
        $todo = $retry;
    }
    curl_multi_close($mh);
    if (!empty($retry)) foreach ($todo as [$pair, $day]) if (hist_state($pair, $day) === null) hist_fetch_one($pair, $day);
}

/** single download from both sources with a short retry (used for stragglers / no curl_multi) */
function hist_fetch_one(string $pair, string $day): void {
    foreach ([sprintf(HIST_URL, (int)substr($day, 0, 4), $pair, $pair, $day), sprintf(HIST_URL2, $pair, $pair, $day)] as $url) {
        foreach ([0, 2] as $pause) {
            if ($pause) sleep($pause);
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 25,
                                    CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => 'TradeedifyApp/1.0', CURLOPT_ENCODING => '']);
            $body = (string)curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code === 200 && strpos($body, 'time,') === 0) {
                $path = hist_tmp_dir() . "/FX_$pair-$day.csv";
                hist_state($pair, $day, @file_put_contents($path, $body) !== false ? $path : '');
                return;
            }
            if ($code === 404) break;                                   // not in this repo: try the next source
        }
    }
    hist_state($pair, $day, '');
}

/** candles of one IST day keyed by unix time: ['o','h','l','c'] */
function hist_day(string $pair, string $day): array {
    static $mem = [];
    $k = "$pair|$day";
    if (isset($mem[$k])) return $mem[$k];
    if (count($mem) > 400) $mem = [];
    $p = hist_local($pair, $day);
    if ($p === null) { hist_prefetch([[$pair, $day]]); $p = hist_local($pair, $day); }
    $out = [];
    if ($p && ($fh = fopen($p, 'r'))) {
        fgetcsv($fh);
        while (($r = fgetcsv($fh)) !== false) {
            if (count($r) >= 5 && is_numeric($r[0])) $out[(int)$r[0]] = ['o' => (float)$r[1], 'h' => (float)$r[2], 'l' => (float)$r[3], 'c' => (float)$r[4]];
        }
        fclose($fh);
    }
    return $mem[$k] = $out;
}

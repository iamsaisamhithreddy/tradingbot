<?php
/**
 * feed_backup.php: backup candle feed
 * ----------------------------------------------------------------------------
 * Cron, every minute:
 *   /usr/local/bin/php /home/USER/public_html/windows-app/feed_backup.php >/dev/null 2>&1
 *
 * What it does
 *   - Reads the primary feed's heartbeat (esp_status.json, written by check_esp.php).
 *   - If the primary feed has been silent for more than PRIMARY_TIMEOUT_SEC (900 s),
 *     the server takes over and does exactly what the primary feed does:
 *       every 5 min : 20 pairs x 20 M5 bars from mds-api.forexfactory.com  -> POST raw JSON to dataset/add.php
 *       every 1 min : latest close for 20 pairs                             -> POST to update_price.php
 *   - As soon as the primary feed's heartbeat comes back, the backup stops by itself.
 *   - Writes notify_data/feed_status.json for the desktop app (feed_status.php).
 *
 * Manual test in a browser (runs one cycle, shows what happened):
 *   https://tradeedify.in/windows-app/feed_backup.php?key=APP_KEY&test=1
 */

require __DIR__ . '/config.php';
date_default_timezone_set('Asia/Kolkata');

/* ------------------------------- settings ------------------------------- */
const PRIMARY_TIMEOUT_SEC = 900;     // primary feed silent this long -> backup takes over
const ADD_URL     = 'https://tradeedify.in/dataset/add.php';
const PRICE_URL   = 'https://tradeedify.in/update_price.php';
const FF_BARS_URL = 'https://mds-api.forexfactory.com/bars';
const BARS_PER_SCAN = 20;            // same as the primary feed
const PAIRS = ['AUD/CAD', 'AUD/CHF', 'AUD/JPY', 'AUD/USD', 'CAD/JPY', 'CHF/JPY', 'EUR/AUD', 'EUR/CAD',
               'EUR/CHF', 'EUR/GBP', 'EUR/JPY', 'EUR/USD', 'GBP/AUD', 'GBP/CAD', 'GBP/CHF', 'GBP/JPY',
               'GBP/USD', 'USD/CAD', 'USD/CHF', 'USD/JPY'];
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

/* ------------------------------- access -------------------------------- */
$isCli  = PHP_SAPI === 'cli';
$isTest = !$isCli && isset($_GET['test']);
if (!$isCli) {
    if (($_GET['key'] ?? '') !== APP_KEY) { http_response_code(403); exit('Forbidden'); }
    header('Content-Type: text/plain; charset=utf-8');
}
function say(string $s): void { global $isTest; if ($isTest) { echo $s, "\n"; @ob_flush(); flush(); } }

/* -------------------------------- files -------------------------------- */
$hbFile = null;
foreach (array_filter([
    ($_SERVER['DOCUMENT_ROOT'] ?? '') ? $_SERVER['DOCUMENT_ROOT'] . '/esp_status.json' : '',
    dirname(__DIR__) . '/esp_status.json',
]) as $f) { if (is_file($f)) { $hbFile = $f; break; } }

if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
$stateFile  = DATA_DIR . '/feed_backup_state.json';
$statusFile = DATA_DIR . '/feed_status.json';

$lock = fopen(DATA_DIR . '/feed_backup.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { say('Another run is in progress.'); exit; }

function rj(string $f, array $def = []): array { $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : null; return is_array($d) ? $d : $def; }
function wj(string $f, array $d): void { $t = $f . '.tmp'; file_put_contents($t, json_encode($d, JSON_PRETTY_PRINT)); rename($t, $f); }

$now   = time();
$state = rj($stateFile, ['active' => false, 'since' => null, 'last_scan' => 0, 'last_price' => 0, 'last_ok' => 0, 'last_err' => null]);

/* ---------------------------- primary feed ----------------------------- */
$hb = $hbFile ? rj($hbFile) : [];
$lastSeen = (int)($hb['last_seen'] ?? 0);
$silent   = $lastSeen ? $now - $lastSeen : PHP_INT_MAX;
say('Primary feed last heartbeat: ' . ($lastSeen ? "$silent s ago" : 'never') . ($hbFile ? '' : ' (esp_status.json not found)'));

/* market closed: Saturday 04:00 IST -> Monday 03:00 IST */
$dow = (int)date('N', $now); $hm = date('H:i', $now);
$weekend = ($dow === 6 && $hm >= '04:00') || $dow === 7 || ($dow === 1 && $hm < '03:00');

$needBackup = $silent > PRIMARY_TIMEOUT_SEC && !$weekend;

if (!$needBackup) {
    if ($state['active']) say('Primary feed is back. Backup stopped.');
    $state['active'] = false; $state['since'] = null;
    wj($stateFile, $state);
    write_status($statusFile, $state, $silent, $weekend);
    say($weekend ? 'Market closed, nothing to do.' : 'Primary feed is fine, backup not needed.');
    if (!$isTest) exit;
    if ($weekend) exit;
    say('(test mode: running one backup cycle anyway)');
}

if (!$state['active'] && $needBackup) { $state['active'] = true; $state['since'] = $now; $state['last_scan'] = 0; }

/* ------------------------------ fetching ------------------------------- */
/** GET many URLs in parallel. Returns [url => [code, body]] */
function multi_get(array $urls): array {
    $mh = curl_multi_init(); $hs = [];
    foreach ($urls as $k => $u) {
        $ch = curl_init($u);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => ['User-Agent: ' . UA, 'Accept: application/json, text/plain, */*']]);
        curl_multi_add_handle($mh, $ch); $hs[$k] = $ch;
    }
    do { $st = curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 1.0); } while ($run && $st === CURLM_OK);
    $out = [];
    foreach ($hs as $k => $ch) {
        $out[$k] = [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), (string)curl_multi_getcontent($ch), curl_error($ch)];
        curl_multi_remove_handle($mh, $ch); curl_close($ch);
    }
    curl_multi_close($mh);
    return $out;
}
function post_json(string $url, string $body): int {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'User-Agent: Mozilla/5.0']]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code;
}
function bars_url(string $pair, int $to, int $n): string {
    return FF_BARS_URL . '?to=' . $to . '&interval=M5&instrument=' . rawurlencode($pair) . '&per_page=' . $n;
}
/** last "close" value in the payload, same way the primary feed reads it */
function last_close(string $payload): ?string {
    if (!preg_match_all('/"close"\s*:\s*([0-9.]+)/', $payload, $m) || !$m[1]) return null;
    return end($m[1]);
}

$errors = [];

/* every 5 min (just after each candle close) or right after taking over: candles -> add.php */
$slotStart = intdiv($now, 300) * 300;
if ($isTest || $state['last_scan'] < $slotStart) {
    if (!$isTest && $now - $slotStart < 15) { sleep(15 - ($now - $slotStart)); $now = time(); }   // let the API finish the just-closed candle
    $res = multi_get(array_combine(PAIRS, array_map(fn($p) => bars_url($p, $now, BARS_PER_SCAN), PAIRS)));
    $ok = 0;
    foreach ($res as $pair => [$code, $body, $err]) {
        if ($code === 200 && strpos($body, '"close"') !== false) {
            $pc = post_json(ADD_URL, $body);
            if ($pc >= 200 && $pc < 300) $ok++; else $errors[] = "$pair: add.php HTTP $pc";
        } else {
            $errors[] = "$pair: API HTTP $code" . ($err ? " ($err)" : '');
        }
    }
    say("Candles: $ok/" . count(PAIRS) . ' pairs saved to add.php');
    if ($ok > 0) { $state['last_scan'] = $now; $state['last_ok'] = $now; }
}

/* every minute: live prices -> update_price.php */
$res = multi_get(array_combine(PAIRS, array_map(fn($p) => bars_url($p, $now, 1), PAIRS)));
$ok = 0;
foreach ($res as $pair => [$code, $body, $err]) {
    $close = $code === 200 ? last_close($body) : null;
    if ($close === null) { $errors[] = "$pair: price HTTP $code"; continue; }
    $pc = post_json(PRICE_URL, json_encode(['pair_name' => str_replace('/', '', $pair), 'current_price' => (float)$close]));
    if ($pc >= 200 && $pc < 300) $ok++;
}
say("Live prices: $ok/" . count(PAIRS) . ' pairs updated');
if ($ok > 0) { $state['last_price'] = $now; $state['last_ok'] = $now; }

$state['last_err'] = $errors ? implode('; ', array_slice($errors, 0, 5)) : null;
if ($errors) { say('Problems: ' . $state['last_err']); error_log('FEED BACKUP: ' . $state['last_err']); }

wj($stateFile, $state);
write_status($statusFile, $state, $silent, $weekend);

/* ----------------------------- app status ------------------------------ */
function write_status(string $file, array $state, int $silent, bool $weekend): void {
    $now = time();
    $primaryOk = $silent <= 45;   // same "online" rule as the monitor page
    $source = $weekend ? 'closed'
        : ($primaryOk ? 'primary'
        : ($silent <= PRIMARY_TIMEOUT_SEC ? 'delayed'            // primary silent, backup not started yet
        : ($state['active'] && $state['last_ok'] && $now - $state['last_ok'] < 600 ? 'backup' : 'down')));
    wj($file, [
        'updated_ts'      => $now,
        'source'          => $source,               // primary | delayed | backup | down | closed
        'takeover_in'     => $source === 'delayed' ? PRIMARY_TIMEOUT_SEC - $silent : null,
        'primary_ok'      => $primaryOk,
        'primary_silent'  => $silent === PHP_INT_MAX ? null : $silent,
        'backup_active'   => (bool)$state['active'],
        'backup_since'    => $state['since'],
        'last_candles'    => $state['last_scan'] ?: null,
        'last_prices'     => $state['last_price'] ?: null,
        'error'           => $state['last_err'],
    ]);
}

<?php
// =============================================================================
// UPGRADE V2 — DATA SOURCE
//   * current IST WEEK (Monday -> today)  -> the hosting's live file (never deleted)
//   * every other day                    -> downloaded from GitHub to temp_dir, caller must release() (= delete)
//         1. Historical-Dataset-{YEAR}   2. tradingbot/dataset/dataset (recent days not yet in the yearly repo)
// =============================================================================

/** true for days of the current IST week (Monday .. today): those are read from the hosting, everything else from GitHub */
function is_local_day(string $date): bool
{
    $now = new DateTime('now', new DateTimeZone('Asia/Kolkata'));
    $monday = (clone $now)->modify('-' . ((int)$now->format('N') - 1) . ' days')->format('Y-m-d');
    return $date >= $monday && $date <= $now->format('Y-m-d');
}

/** GitHub URLs to try for one day file, in order */
function github_day_urls(array $cfg, string $pair, string $date): array
{
    $name = "FX_{$pair}-{$date}.csv";
    return [
        "https://raw.githubusercontent.com/{$cfg['github_owner']}/{$cfg['repo_prefix']}" . substr($date, 0, 4) . "/{$cfg['branch']}/{$pair}/{$name}",
        "https://raw.githubusercontent.com/{$cfg['github_owner']}/tradingbot/main/dataset/dataset/{$pair}/{$name}",
    ];
}

// Returns ['path'=>string, 'temp'=>bool] or null when no file exists for that day.
function acquire_day_file(array $cfg, string $pair, string $date): ?array
{
    $name = "FX_{$pair}-{$date}.csv";

    if (is_local_day($date)) {
        $p = rtrim($cfg['local_dir'], '/\\') . "/{$pair}/{$name}";
        return is_file($p) ? ['path' => $p, 'temp' => false] : null;
    }

    if (!is_dir($cfg['temp_dir'])) @mkdir($cfg['temp_dir'], 0755, true);
    $tmp = $cfg['temp_dir'] . '/' . $name . '.' . getmypid();
    $code = 0; $err = ''; $url = '';

    foreach (github_day_urls($cfg, $pair, $date) as $url) {
        // retry transient failures (network error, 429, 5xx) with growing pauses: 1s, 3s, 6s, 10s
        foreach ([0, 1, 3, 6, 10] as $pause) {
            if ($pause) sleep($pause);
            $fh = fopen($tmp, 'wb');
            if (!$fh) throw new RuntimeException("Cannot write temp file {$tmp}");
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30]);
            $ok   = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err  = curl_error($ch);
            curl_close($ch);
            fclose($fh);
            if ($ok && $code === 200) return ['path' => $tmp, 'temp' => true];
            if ($code === 404) break;                              // not in this repo -> next source
            $transient = ($code === 0 || $code === 429 || $code >= 500);
            if (!$transient) break;
        }
        @unlink($tmp);
        if ($code !== 404) break;                                  // a real error: don't hide it behind the next source
    }
    @unlink($tmp);
    if ($code === 404) return null;                                // in no repo: weekend / holiday
    throw new RuntimeException("GitHub fetch failed (HTTP {$code} {$err}) for {$url}");
}

function release_day_file(?array $f): void
{
    if ($f && $f['temp'] && is_file($f['path'])) @unlink($f['path']);
}

// Reads one day file -> candles sorted by time (only candles belonging to $date in IST).
// CSV header: time,open,high,low,close,"Pattern Alert",Volume
function read_day_candles(string $path, string $date): array
{
    $ist = new DateTimeZone('Asia/Kolkata');
    $out = [];
    $fh  = fopen($path, 'r');
    if (!$fh) return $out;
    fgetcsv($fh, 0, ',', '"', ''); // header
    while (($d = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        if (count($d) < 6 || !is_numeric($d[0])) continue;
        $t = (int)$d[0];
        if ($t < 1000000000) continue;
        // CSV time is Unix (UTC) -> convert to IST first; everything downstream (date, signal window,
        // session end, DB timestamps) is based on this IST value. 'time' stays the epoch for arithmetic.
        $dt = (new DateTime('@' . $t))->setTimezone($ist);
        if ($dt->format('Y-m-d') !== $date) continue;
        $out[] = ['time' => $t, 'ist' => $dt->format('Y-m-d H:i:s'), 'open' => (float)$d[1], 'high' => (float)$d[2],
                  'low' => (float)$d[3], 'close' => (float)$d[4], 'alert' => (int)$d[5]];
    }
    fclose($fh);
    usort($out, fn($a, $b) => $a['time'] <=> $b['time']);
    return $out;
}

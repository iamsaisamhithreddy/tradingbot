<?php
/**
 * fflc.php — live FFLC setups board for the Tradeedify desktop app
 * URL      : https://tradeedify.in/windows-app/fflc.php?key=APP_KEY
 * Data     : notify_data/fflc_board.json, written every ~10 s by price_track_send_alerts.php
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require __DIR__ . '/config.php';
tdfy_check_app_key();

$file = DATA_DIR . '/fflc_board.json';
$board = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;

if (!is_array($board)) {
    echo json_encode(['ok' => true, 'engine' => 'not_running', 'updated_ts' => null, 'setups' => []]);
    exit;
}

$age = time() - (int)($board['updated_ts'] ?? 0);
echo json_encode([
    'ok'         => true,
    'engine'     => $age > 120 ? 'stale' : (!empty($board['error']) ? 'error' : (!empty($board['weekend']) ? 'weekend' : 'running')),
    'error'      => $board['error'] ?? null,
    'age_sec'    => $age,
    'server_ts'  => time(),
    'updated_ts' => $board['updated_ts'] ?? null,
    'monday'     => !empty($board['monday']),
    'window'     => $board['window'] ?? '12:30–21:30',
    'in_window'  => $board['in_window'] ?? true,
    'guard'      => $board['guard'] ?? null,
    'stale_pairs'=> $board['stale_pairs'] ?? [],
    'setups'     => $board['setups'] ?? [],
], JSON_UNESCAPED_UNICODE);
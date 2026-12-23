<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/maintenance_check.php';
// Where we will temporarily store the ESP's latest vitals
$statusFile = __DIR__ . '/esp_status.json';

// =========================================================================
// BACKEND: Catch the heartbeat from the ESP8266
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);
    
    if ($data) {
        // Add server-side data to what the ESP sent
        $data['last_seen'] = time();
        $data['public_ip'] = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
        
        // Save it!
        file_put_contents($statusFile, json_encode($data));
        echo "Heartbeat logged successfully.";
    }
    exit;
}

// =========================================================================
// FRONTEND: Display the Dashboard to you
// =========================================================================
header('Content-Type: text/html; charset=UTF-8');
$status = [
    'last_seen' => 0, 'ip' => 'Waiting for data...', 'public_ip' => 'Waiting...', 
    'rssi' => 0, 'free_heap' => 0, 'uptime' => 0
];

if (file_exists($statusFile)) {
    $status = json_decode(file_get_contents($statusFile), true);
}

// Calculate how long ago the board checked in
$seconds_ago = time() - $status['last_seen'];

// CHANGED: If it fails to check in within 45 seconds, it's officially OFFLINE
$is_online = ($status['last_seen'] > 0 && $seconds_ago < 45);
$statusColor = $is_online ? '#10b981' : '#ef4444';
$statusText = $is_online ? 'LIVE &middot; PRIMARY FEED' : 'PRIMARY FEED OFFLINE';

// Backup feed (windows-app/feed_backup.php takes over after 900 s of silence)
$bk = [];
$bkFile = __DIR__ . '/windows-app/notify_data/feed_backup_state.json';
if (is_file($bkFile)) $bk = json_decode((string)file_get_contents($bkFile), true) ?: [];
$bkActive = !$is_online && !empty($bk['active']);
if ($bkActive) { $statusColor = '#f59e0b'; $statusText = 'BACKUP FEED ACTIVE'; }
$ago = function($ts) { return $ts ? (time() - (int)$ts) . ' seconds ago' : '-'; };

// Convert uptime seconds into Hours/Minutes
$uptimeMins = floor($status['uptime'] / 60);
$uptimeHours = floor($uptimeMins / 60);
$uptimeMins = $uptimeMins % 60;

// ── DEBUG LOG (last 20 lines of add_debug.log) ──────────────────
$debugLogFile = __DIR__ . '/dataset/add_debug.log';
$debugLines = [];
if (file_exists($debugLogFile)) {
    $all = file($debugLogFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $debugLines = array_slice($all, -40); // last 40 lines
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Candle Feed Monitor</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #0f172a; color: white; padding: 2rem; display: flex; justify-content: center; }
        .dashboard { background: #1e293b; padding: 30px; border-radius: 12px; width: 100%; max-width: 500px; box-shadow: 0 10px 25px rgba(0,0,0,0.5); }
        h2 { margin-top: 0; color: #f8fafc; border-bottom: 1px solid #334155; padding-bottom: 15px; }
        .status-badge { background: <?php echo $statusColor; ?>; color: white; padding: 8px 12px; border-radius: 6px; font-weight: bold; display: inline-block; margin-bottom: 20px; font-size: 14px; letter-spacing: 1px; }
        .metric { display: flex; justify-content: space-between; padding: 12px 0; border-bottom: 1px solid #334155; }
        .metric span.label { color: #94a3b8; font-weight: 500; }
        .metric span.value { font-weight: bold; color: #e2e8f0; }
        .footer { margin-top: 20px; text-align: center; font-size: 12px; color: #64748b; }
    </style>
</head>
<body>
    <div class="dashboard">
        <h2>&#128225; Candle Feed Monitor</h2>
        <div class="status-badge"><?php echo $statusText; ?></div>
        
        <div class="metric">
            <span class="label">Last Check-in:</span>
            <span class="value"><?php echo $status['last_seen'] > 0 ? $seconds_ago . " seconds ago" : "Never"; ?></span>
        </div>
        <div class="metric">
            <span class="label">Feed Local IP:</span>
            <span class="value"><?php echo htmlspecialchars($status['ip']); ?></span>
        </div>
        <div class="metric">
            <span class="label">Public IP:</span>
            <span class="value"><?php echo htmlspecialchars($status['public_ip']); ?></span>
        </div>
        <div class="metric">
            <span class="label">Wi-Fi Signal (RSSI):</span>
            <span class="value"><?php echo $status['rssi']; ?> dBm</span>
        </div>
        <div class="metric">
            <span class="label">Available RAM (Heap):</span>
            <span class="value"><?php echo number_format($status['free_heap']); ?> bytes</span>
        </div>
        <div class="metric">
            <span class="label">Continuous Uptime:</span>
            <span class="value"><?php echo "{$uptimeHours}h {$uptimeMins}m"; ?></span>
        </div>
        
        <div class="metric">
            <span class="label">Backup Feed:</span>
            <span class="value"><?php echo $bkActive ? 'Running since ' . gmdate('H:i', (int)$bk['since'] + 19800) . ' IST' : ($is_online ? 'Standby' : 'Starts after 15 min of silence'); ?></span>
        </div>
        <?php if ($bkActive): ?>
        <div class="metric">
            <span class="label">Backup last candles:</span>
            <span class="value"><?php echo $ago($bk['last_scan'] ?? 0); ?></span>
        </div>
        <div class="metric">
            <span class="label">Backup last prices:</span>
            <span class="value"><?php echo $ago($bk['last_price'] ?? 0); ?></span>
        </div>
        <?php endif; ?>
        <?php if (!empty($bk['last_err']) && $bkActive): ?>
        <div class="metric"><span class="label">Backup problems:</span><span class="value" style="font-size:12px;max-width:60%;text-align:right"><?php echo htmlspecialchars($bk['last_err']); ?></span></div>
        <?php endif; ?>

        <div class="footer">Auto-refreshes every 30 seconds...</div>

        <!-- ── ADD.PHP DEBUG LOG ── -->
        <div style="margin-top:24px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                <span style="color:#94a3b8;font-size:13px;font-weight:600;">📋 add.php Debug Log</span>
                <span style="color:#475569;font-size:11px;">last 40 lines · live</span>
            </div>
            <div style="background:#0f172a;border:1px solid #334155;border-radius:8px;padding:12px;max-height:320px;overflow-y:auto;font-family:'Courier New',monospace;font-size:11.5px;line-height:1.7;">
                <?php if (empty($debugLines)): ?>
                    <span style="color:#475569;">No log yet — waiting for ESP32 to send data...</span>
                <?php else: ?>
                    <?php foreach (array_reverse($debugLines) as $line): ?>
                        <?php
                            $line = htmlspecialchars($line, ENT_QUOTES, 'UTF-8');
                            if (strpos($line, 'RECEIVED') !== false || strpos($line, 'candles') !== false) {
                                $color = '#34d399'; // green
                            } elseif (strpos($line, 'BAD') !== false || strpos($line, 'EMPTY') !== false) {
                                $color = '#f87171'; // red
                            } elseif (strpos($line, 'First') !== false || strpos($line, 'Last') !== false) {
                                $color = '#94a3b8'; // grey indent
                            } else {
                                $color = '#cbd5e1';
                            }
                        ?>
                        <div style="color:<?php echo $color; ?>;"><?php echo $line; ?></div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <script>
        // Reload the page automatically to keep the dashboard live
        setTimeout(() => { window.location.reload(); }, 15000);
    </script>
</body>
</html>
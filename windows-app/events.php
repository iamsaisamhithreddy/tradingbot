<?php
/**
 * events.php — upcoming economic news for the Tradeedify desktop app
 * URL      : https://tradeedify.in/windows-app/events.php?key=APP_KEY
 * Settings : config.php (same folder) — EVENTS_TIMEZONE tells which timezone event_time is stored in
 * Table    : economic_events (id, event_name, impact, event_time)
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require __DIR__ . '/config.php';
tdfy_check_app_key();

if (!defined('EVENTS_TIMEZONE')) define('EVENTS_TIMEZONE', 'Asia/Kolkata');

// impact column is varchar → turn whatever is stored into high / medium / low
function impact_level($v) {
    $v = strtolower(trim((string)$v));
    if (in_array($v, ['3', 'high', 'h', 'red'], true)) return 'high';
    if (in_array($v, ['2', 'medium', 'med', 'm', 'orange', 'moderate'], true)) return 'medium';
    if (in_array($v, ['holiday', 'non-economic', 'gray', 'grey'], true)) return 'holiday';
    return 'low';
}

try {
    $tz  = new DateTimeZone(EVENTS_TIMEZONE);
    $ist = new DateTimeZone('Asia/Kolkata');

    // window: 6 hours ago → 7 days ahead (in the table's own timezone)
    $from = (new DateTime('now', $tz))->modify('-6 hours')->format('Y-m-d H:i:s');
    $to   = (new DateTime('now', $tz))->modify('+7 days')->format('Y-m-d H:i:s');

    $stmt = tdfy_db()->prepare("
        SELECT id, event_name, impact, event_time
        FROM economic_events
        WHERE event_time BETWEEN ? AND ?
        ORDER BY event_time ASC, id ASC
        LIMIT 600
    ");
    $stmt->execute([$from, $to]);

    $events = [];
    foreach ($stmt as $row) {
        $dt = new DateTime($row['event_time'], $tz);
        $istDt = (clone $dt)->setTimezone($ist);
        $events[] = [
            'id'       => (int)$row['id'],
            'name'     => (string)$row['event_name'],
            'impact'   => (string)$row['impact'],
            'level'    => impact_level($row['impact']),
            'ts'       => $dt->getTimestamp() * 1000,          // exact moment (ms) — app counts down to this
            'time_ist' => $istDt->format('D d M, h:i A'),       // for checking against ForexFactory
        ];
    }

    echo json_encode([
        'ok'        => true,
        'timezone'  => EVENTS_TIMEZONE,
        'server_ts' => time() * 1000,
        'events'    => $events,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'events error: ' . $e->getMessage()]);
}